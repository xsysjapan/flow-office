<?php

namespace App\Domain\Workflow\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Leave\Support\LeaveApprovalRequirement;
use App\Domain\Workflow\Aggregates\WorkflowRequestAggregate;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Support\BackOfficeTaskSettingsSnapshot;
use App\Models\RequestType;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;
use Illuminate\Support\Str;

/**
 * @implements CommandHandler<DraftWorkflowRequest>
 */
class DraftWorkflowRequestHandler implements CommandHandler
{
    public function __construct(
        private EffectiveAccessResolver $access,
        private LeaveApprovalRequirement $leaveApprovalRequirement,
    ) {}

    public function handle(Command $command): WorkflowRequest
    {
        assert($command instanceof DraftWorkflowRequest);

        // 休暇・振替休日の申請で承認が不要な設定なら、ワークフローの下書きは拒否する(直接の申請の入口から行う)。
        $rejection = $this->leaveApprovalRequirement->workflowDraftRejection($command->subjectType);

        if ($rejection !== null) {
            throw new DomainRuleException($rejection);
        }

        if ($command->resubmissionOf !== null) {
            $this->assertResubmittable($command);
        }

        // subject指定(月次勤怠・経費精算)の場合は申請種別マスタを持たないため、
        // RequestTypeの検索も申請権限チェックも行わない。title・applicantUserId・
        // approverUserIdは呼び出し元(対象ドメイン側のReactor)が用意した値をそのまま使う。
        $requestType = $command->subjectType !== null
            ? null
            : $this->resolveRequestType($command);

        $workflowRequestId = (string) Str::uuid();

        // 申請種別マスタを持つ申請は、バックオフィスの設定を申請時点の値でイベントに入れる(承認時点のマスタの値を使わない)。
        $backofficeTaskSettings = $requestType !== null
            ? BackOfficeTaskSettingsSnapshot::fromRequestType($requestType)
            : null;

        WorkflowRequestAggregate::retrieve($workflowRequestId)
            ->draft(
                requestTypeId: $requestType?->id,
                requestTypeCode: $requestType?->code,
                applicantUserId: $command->applicantUserId,
                title: $command->title,
                formData: $command->formData,
                approverUserId: $command->approverUserId,
                subjectType: $command->subjectType,
                subjectId: $command->subjectId,
                resubmissionOf: $command->resubmissionOf,
                backofficeTaskSettings: $backofficeTaskSettings,
            )
            ->persist();

        return WorkflowRequest::query()->findOrFail($workflowRequestId);
    }

    /**
     * 「申請し直す」の元の検証: 同じ申請者・元が差戻しまたは却下・同じ種類(汎用は申請種別コード、それ以外はsubject_type)。
     * 元の申請は残し、新しい申請IDで作る(差戻し・却下は最終の結果)。
     */
    private function assertResubmittable(DraftWorkflowRequest $command): void
    {
        $origin = WorkflowRequest::query()->with('requestType')->find($command->resubmissionOf);

        if ($origin === null) {
            throw new DomainRuleException('申請し直す元の申請が見つかりません。');
        }

        if ($origin->applicant_user_id !== $command->applicantUserId) {
            throw new DomainRuleException('自分が作成した申請のみ申請し直せます。');
        }

        if (! in_array($origin->status, [WorkflowRequestStatus::RETURNED, WorkflowRequestStatus::REJECTED], true)) {
            throw new DomainRuleException('差し戻された申請・却下された申請のみ申請し直せます。');
        }

        $sameKind = $command->subjectType !== null
            ? $origin->subject_type === $command->subjectType
            : $origin->subject_type === null && $origin->requestType?->code === $command->requestTypeCode;

        if (! $sameKind) {
            throw new DomainRuleException('元の申請と同じ種類の申請のみ申請し直せます。');
        }
    }

    private function resolveRequestType(DraftWorkflowRequest $command): RequestType
    {
        $requestType = RequestType::query()
            ->where('code', $command->requestTypeCode)
            ->where('is_active', true)
            ->first();

        if ($requestType === null) {
            throw new DomainRuleException("申請種別 [{$command->requestTypeCode}] は存在しないか無効です。");
        }

        $applicantRoleCodes = $this->access
            ->roles(User::query()->findOrFail($command->applicantUserId))
            ->all();

        if (! $requestType->isEligibleForRoles($applicantRoleCodes)) {
            throw new DomainRuleException("申請種別 [{$requestType->name}] を申請する権限がありません。");
        }

        return $requestType;
    }
}
