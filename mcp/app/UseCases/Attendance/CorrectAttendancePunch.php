<?php

namespace App\UseCases\Attendance;

use App\UseCases\Ports\BackendPort;

/**
 * 打刻の訂正(UC-A013)。元の打刻は「訂正済み」として残り、訂正後の値は時刻指定の新しい打刻として追記される。
 * 訂正できるかどうか(状態・提出済み月・他人の打刻)はbackendが判定する。
 * reason は任意。指定されたときだけ本文に含める(無ければ送らない。backendも任意として受ける)。
 */
class CorrectAttendancePunch
{
    public function __construct(private readonly BackendPort $backend) {}

    public function handle(string $punchId, string $punchType, string $punchedAt, ?string $reason): mixed
    {
        $body = [
            'punch_type' => $punchType,
            'punched_at' => $punchedAt,
        ];

        if ($reason !== null) {
            $body['reason'] = $reason;
        }

        return $this->backend->put('/attendance-punches/'.$punchId, $body);
    }
}
