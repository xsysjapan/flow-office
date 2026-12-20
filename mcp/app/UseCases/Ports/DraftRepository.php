<?php

namespace App\UseCases\Ports;

/**
 * mcp/自身のDBの月次勤怠下書き(monthly_attendance_drafts・field_provenances)へのポート。
 * 実装は Persistence\EloquentDraftRepository、テストは InMemoryDraftRepository。
 */
interface DraftRepository
{
    /** 本人の下書きだけを返す(他人の下書きや存在しないIDはnull)。 */
    public function findForUser(int $userId, int $draftId): ?DraftSnapshot;

    /**
     * 未確認のAI推定値のうち重要項目の項目名一覧。
     *
     * @return list<string>
     */
    public function unconfirmedImportantFields(int $draftId): array;

    /** 申請済みに更新し、更新後の下書きを返す(status=SUBMITTED・submitted_at=現在時刻)。 */
    public function markSubmitted(int $draftId): DraftSnapshot;
}
