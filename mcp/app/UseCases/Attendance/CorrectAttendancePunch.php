<?php

namespace App\UseCases\Attendance;

use App\UseCases\Ports\BackendPort;

/**
 * 打刻の訂正(UC-A013)。元の打刻は「訂正済み」として残り、訂正後の値は時刻指定の新しい打刻として追記される。
 * 訂正できるかどうか(状態・提出済み月・他人の打刻・未来時刻)はbackendが判定する。
 */
class CorrectAttendancePunch
{
    public function __construct(private readonly BackendPort $backend) {}

    public function handle(string $punchId, string $punchType, string $punchedAt, string $reason): mixed
    {
        return $this->backend->put('/attendance-punches/'.$punchId, [
            'punch_type' => $punchType,
            'punched_at' => $punchedAt,
            'reason' => $reason,
        ]);
    }
}
