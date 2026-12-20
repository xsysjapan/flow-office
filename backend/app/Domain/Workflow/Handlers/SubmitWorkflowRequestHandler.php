<?php

namespace App\Domain\Workflow\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Workflow\Aggregates\WorkflowRequestAggregate;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Jobs\SendNotificationJob;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;
use Illuminate\Validation\ValidationException;

/**
 * @implements CommandHandler<SubmitWorkflowRequest>
 */
class SubmitWorkflowRequestHandler implements CommandHandler
{
    public function __construct(private EffectiveAccessResolver $access) {}

    public function handle(Command $command): WorkflowRequest
    {
        assert($command instanceof SubmitWorkflowRequest);

        $workflowRequest = WorkflowRequest::query()->with('requestType')->findOrFail($command->workflowRequestId);

        // Reactorからの提出は、既に提出済み(下書き以外)なら何もせず正常終了する(冪等)。
        if ($command->viaReactor && $workflowRequest->status !== WorkflowRequestStatus::DRAFT) {
            return $workflowRequest;
        }

        // viaReactorの提出は申請者本人によるリクエストではないため本人チェックをスキップし、
        // 記録する提出者IDに連鎖の起点の操作者(initiatedByUserId)を使う。
        $submittedByUserId = $command->viaReactor
            ? ($command->initiatedByUserId ?? $command->submittedByUserId)
            : $command->submittedByUserId;

        if (! $command->viaReactor && $workflowRequest->applicant_user_id !== $command->submittedByUserId) {
            throw new DomainRuleException('自分が作成した申請のみ申請できます。');
        }

        // 差戻しは最終の結果で、同じワークフローは提出し直せない(再申請は「申請し直す」で新しいワークフローを作る)。
        if ($workflowRequest->status === WorkflowRequestStatus::RETURNED) {
            throw new DomainRuleException('差し戻された申請は提出できません。「申請し直す」から新しい申請を作成してください。');
        }

        if ($workflowRequest->status !== WorkflowRequestStatus::DRAFT) {
            throw new DomainRuleException('この申請は現在のステータスからは提出できません。');
        }

        // subject_type付きの行(月次勤怠・経費精算)は申請種別マスタを持たない(requestTypeがnull)
        // ため、申請種別由来の必須チェックは行わない。承認者の必須チェックは種別を問わず行う。
        if ($workflowRequest->requestType?->requires_attachment && ! $workflowRequest->attachments()->exists()) {
            throw new DomainRuleException('この申請種別は添付ファイルが必須です。');
        }

        // 業務側が承認不要と判定した提出(viaReactor かつ autoApproval)は承認者を持たない
        // (指定されていても記録しない)。承認は各ドメインの自動承認イベントを受けたReactorが
        // approvedByUserId=nullで行う。それ以外は承認者が必須。
        $skipsApprovalPermission = $command->viaReactor && $command->autoApproval;
        $approverUserId = $skipsApprovalPermission
            ? null
            : ($command->approverUserId ?? $workflowRequest->approver_user_id);
        if ($approverUserId === null && ! $skipsApprovalPermission) {
            throw ValidationException::withMessages(['approver_user_id' => ['承認者を指定してください。']]);
        }

        // 承認者に申請者本人を指定した場合、承認待ちのまま自分の承認操作を待つ状態にはせず、
        // 提出と同時に承認をスキップして確定させる(「承認不要」設定とは別物で、承認ルート
        // 自体はあるが実質的な承認者がいないケースを指す)。approvedByUserIdには申請者自身の
        // IDをそのまま使う(nullは経費精算・月次勤怠等のapproval_skip_threshold/
        // requires_approval=falseによる自動承認の専用センチネルとして各Reactorが「対向ドメイン側で
        // 既に承認済み」の判定に使っているため、ここで転用すると二重承認の抑止が誤作動する)。
        $isSelfApproval = $approverUserId !== null && $approverUserId === $submittedByUserId;

        // 自己承認は承認の権限(承認ルートが通す範囲: global・approval_task)を持つ提出者だけに認める。
        // 提出(イベントの記録)の前に拒否する。Reactor経由でも提出者(initiatedByUserId)で判定し、
        // 例外で連鎖全体(元の申請を含む)が巻き戻る。
        // ただし業務側が承認不要と判定した提出(viaReactor かつ autoApproval)は、承認権限ではなく
        // 業務ルールとして承認が要らないため権限の判定を省く(承認要設定の自己承認は従来どおり要求する)。
        if ($isSelfApproval) {
            $submitter = User::find($submittedByUserId);
            if ($submitter === null || ! $this->access->hasPermissionInAnyScope($submitter, 'approval.execute')) {
                throw ValidationException::withMessages(['approver_user_id' => ['自分自身を承認者にするには、承認を実行する権限が必要です。']]);
            }
        }

        // 他者を承認者に指定した場合も、承認者が承認を実行できる権限(承認ルートが通す範囲)を持つことを
        // 提出の前に確かめる。承認できない人が承認者のまま残ると誰も承認できず止まるため。
        // 提出共通のHandlerで判定し、Controllerや経路ごとには判定を作らない(原則9・17)。
        // 業務側が承認不要と判定した提出(viaReactor かつ autoApproval)は承認者を持たないため対象外。
        if ($approverUserId !== null && ! $isSelfApproval && ! $skipsApprovalPermission) {
            $approver = User::find($approverUserId);
            if ($approver === null || ! $this->access->hasPermissionInAnyScope($approver, 'approval.execute')) {
                throw ValidationException::withMessages(['approver_user_id' => ['指定した承認者には承認を実行する権限がありません。承認者を選び直してください。']]);
            }
        }

        $aggregate = WorkflowRequestAggregate::retrieve($workflowRequest->id)
            ->submit(approverUserId: $approverUserId, submittedByUserId: $submittedByUserId);

        if ($isSelfApproval) {
            $aggregate->approve(approvedByUserId: $submittedByUserId);
        }

        $aggregate->persist();

        $workflowRequest->refresh();

        if (! $isSelfApproval && $approverUserId !== null) {
            $approver = User::find($approverUserId);
            if ($approver !== null) {
                $content = WorkflowRequestNotificationContent::forSubmitted($workflowRequest);

                SendNotificationJob::enqueue(
                    recipient: $approver,
                    title: $content->title,
                    summary: $content->summary,
                    detailUrl: $content->detailUrl,
                );
            }
        }

        return $workflowRequest;
    }
}
