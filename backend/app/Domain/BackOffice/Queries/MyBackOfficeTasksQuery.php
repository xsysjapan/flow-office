<?php

namespace App\Domain\BackOffice\Queries;

use App\Models\BackOfficeTask;
use App\Models\BackOfficeTaskStatus;
use App\Models\User;

/**
 * 本人が担当の、未完了(完了・取消以外)のバックオフィスタスクの件数。overview の tasks ブロックが使う。読み取り専用。
 */
final class MyBackOfficeTasksQuery
{
    public function openAssignedCount(User $user): int
    {
        return BackOfficeTask::query()
            ->where('assigned_user_id', $user->id)
            ->whereNotIn('status', [BackOfficeTaskStatus::COMPLETED, BackOfficeTaskStatus::CANCELLED])
            ->count();
    }
}
