<?php

namespace Tests\Support;

use App\Models\MonthlyDraftStatus;
use App\UseCases\Ports\DraftRepository;
use App\UseCases\Ports\DraftSnapshot;

/**
 * DraftRepository のインメモリ実装(ユースケースのテスト用。DBを使わない)。
 */
final class InMemoryDraftRepository implements DraftRepository
{
    /** @var array<int, array{user_id: int, target_month: string, status: string, unconfirmed: list<string>, submitted_at?: string}> */
    private array $drafts = [];

    /**
     * @param  list<string>  $unconfirmed  未確認のAI推定値(重要項目)の項目名
     */
    public function add(
        int $id,
        int $userId,
        string $status = MonthlyDraftStatus::READY_TO_SUBMIT,
        string $targetMonth = '2026-11',
        array $unconfirmed = [],
    ): self {
        $this->drafts[$id] = ['user_id' => $userId, 'target_month' => $targetMonth, 'status' => $status, 'unconfirmed' => $unconfirmed];

        return $this;
    }

    public function findForUser(int $userId, int $draftId): ?DraftSnapshot
    {
        $draft = $this->drafts[$draftId] ?? null;
        if ($draft === null || $draft['user_id'] !== $userId) {
            return null;
        }

        return $this->snapshot($draftId);
    }

    public function unconfirmedImportantFields(int $draftId): array
    {
        return $this->drafts[$draftId]['unconfirmed'] ?? [];
    }

    public function markSubmitted(int $draftId): DraftSnapshot
    {
        $this->drafts[$draftId]['status'] = MonthlyDraftStatus::SUBMITTED;
        $this->drafts[$draftId]['submitted_at'] = '2026-12-20T00:00:00.000000Z';

        return $this->snapshot($draftId);
    }

    /** 従来の toArray() 相当の全列(インメモリで持つ列だけ)。 */
    private function snapshot(int $draftId): DraftSnapshot
    {
        $draft = $this->drafts[$draftId];

        return new DraftSnapshot($draftId, $draft['target_month'], $draft['status'], [
            'id' => $draftId,
            'user_id' => $draft['user_id'],
            'target_month' => $draft['target_month'],
            'status' => $draft['status'],
            'submitted_at' => $draft['submitted_at'] ?? null,
        ]);
    }

    public function statusOf(int $draftId): string
    {
        return $this->drafts[$draftId]['status'];
    }
}
