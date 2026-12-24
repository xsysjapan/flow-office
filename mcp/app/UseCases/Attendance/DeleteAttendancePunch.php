<?php

namespace App\UseCases\Attendance;

use App\UseCases\Ports\BackendPort;

/**
 * 打刻の削除(UC-A014)。行は物理削除せず「削除済み」として残す。削除できるかどうかはbackendが判定する。
 * reason は任意。指定されたときだけ本文に含める(無ければ送らない。backendも任意として受ける)。
 */
class DeleteAttendancePunch
{
    public function __construct(private readonly BackendPort $backend) {}

    public function handle(string $punchId, ?string $reason): mixed
    {
        $body = $reason === null ? [] : ['reason' => $reason];

        return $this->backend->delete('/attendance-punches/'.$punchId, $body);
    }
}
