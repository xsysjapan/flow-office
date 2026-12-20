<?php

namespace App\UseCases\MonthlyDraft;

use App\Mcp\Support\BackendApiException;
use App\Models\MonthlyDraftStatus;
use App\UseCases\Policy\ConfirmationPolicy;
use App\UseCases\Ports\BackendPort;
use App\UseCases\Ports\DraftRepository;
use RuntimeException;

/**
 * 月次勤怠の申請(mcp/の下書きから、backendの月次提出APIへ送る)。
 * 業務判定の順序: 下書きの存在 → 申請済み → 未確認のAI推定値(確認方針による) → 提出可能な状態。
 * 承認者の検証(権限・自己承認)はbackendが行い、その422はそのまま投げる(ツール側で案内を付ける)。
 */
class SubmitMonthlyAttendance
{
    public const OPERATION = 'submit_monthly_attendance';

    public function __construct(
        private readonly BackendPort $backend,
        private readonly DraftRepository $drafts,
        private readonly ConfirmationPolicy $policy,
    ) {}

    /**
     * @return array{draft: array<string, mixed>, attendance_month: mixed} draft は従来の全列(更新後)
     *
     * @throws RuntimeException 下書きが無い・申請済み・未確認・提出不可の状態
     * @throws BackendApiException backendが拒否した場合(422等)
     */
    public function handle(int $userId, int $draftId, ?string $approverUserId): array
    {
        $draft = $this->drafts->findForUser($userId, $draftId);
        if ($draft === null) {
            throw new RuntimeException('指定された下書きが見つかりません。');
        }

        if ($draft->status === MonthlyDraftStatus::SUBMITTED) {
            throw new RuntimeException('この下書きは既に月次申請済みです。');
        }

        if ($this->policy->requiresConfirmedAiFields(self::OPERATION)) {
            $unconfirmed = $this->drafts->unconfirmedImportantFields($draft->id);
            if ($unconfirmed !== []) {
                throw new RuntimeException(
                    'AI推定値のうちユーザー未確認の重要項目が残っているため申請できません(AI_INFERRED_VALUE_UNCONFIRMED): '
                    .implode(', ', $unconfirmed)
                );
            }
        }

        if ($draft->status !== MonthlyDraftStatus::READY_TO_SUBMIT) {
            throw new RuntimeException('未解決の問題が残っているため申請できません。先に検証を通過させてください。');
        }

        // 承認不要の月は承認者のキーごと送らない(backendは承認者を省略できる)。
        $body = $approverUserId === null ? [] : ['approver_user_id' => $approverUserId];
        $attendanceMonth = $this->backend->post("/attendance/months/{$draft->targetMonth}/submit", $body);

        $submitted = $this->drafts->markSubmitted($draft->id);

        return [
            'draft' => $submitted->attributes,
            'attendance_month' => $attendanceMonth,
        ];
    }
}
