<?php

namespace App\UseCases\Persistence;

use App\Models\FieldProvenance;
use App\Models\MonthlyAttendanceDraft;
use App\Models\MonthlyDraftStatus;
use App\UseCases\Ports\DraftRepository;
use App\UseCases\Ports\DraftSnapshot;

/**
 * DraftRepository のEloquent実装(mcp/自身のDB)。ユースケースからEloquentを隠すための唯一の場所。
 */
class EloquentDraftRepository implements DraftRepository
{
    public function findForUser(int $userId, int $draftId): ?DraftSnapshot
    {
        $draft = MonthlyAttendanceDraft::query()->where('user_id', $userId)->find($draftId);

        return $draft === null ? null : self::snapshot($draft);
    }

    public function unconfirmedImportantFields(int $draftId): array
    {
        return FieldProvenance::latestForEntity(FieldProvenance::ENTITY_MONTHLY_ATTENDANCE_DRAFT, $draftId)
            ->filter(fn (FieldProvenance $provenance) => $provenance->isImportantAndUnconfirmed())
            ->pluck('field_name')
            ->values()
            ->all();
    }

    public function markSubmitted(int $draftId): DraftSnapshot
    {
        $draft = MonthlyAttendanceDraft::query()->findOrFail($draftId);
        $draft->status = MonthlyDraftStatus::SUBMITTED;
        $draft->submitted_at = now();
        $draft->save();

        return self::snapshot($draft->refresh());
    }

    private static function snapshot(MonthlyAttendanceDraft $draft): DraftSnapshot
    {
        return new DraftSnapshot((int) $draft->id, (string) $draft->target_month, (string) $draft->status, $draft->toArray());
    }
}
