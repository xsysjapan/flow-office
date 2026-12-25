<?php

namespace App\UseCases\Leave;

use App\UseCases\Ports\BackendPort;

/**
 * 承認前・直接申請の休暇の取消(POST /{kind}/requests/{id}/cancel)。取消できるかどうかはbackendが判定する。
 * 承認必須の会社で承認済みの休暇は backend が直接取消を拒否する(取消申請のMCP化は対象外)。
 */
class CancelLeaveRequest
{
    public function __construct(private readonly BackendPort $backend) {}

    public function handle(string $kind, string $requestId): mixed
    {
        return $this->backend->post(LeaveKinds::PATHS[$kind].'/'.$requestId.'/cancel');
    }
}
