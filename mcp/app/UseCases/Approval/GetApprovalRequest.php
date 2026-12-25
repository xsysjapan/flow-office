<?php

namespace App\UseCases\Approval;

use App\UseCases\Ports\BackendPort;

/**
 * 申請の詳細(GET /workflow-requests/{id})。閲覧できるかどうかはbackend(申請者・承認者・共有先など)が判定する。
 */
class GetApprovalRequest
{
    public function __construct(private readonly BackendPort $backend) {}

    public function handle(string $requestId): mixed
    {
        return $this->backend->get('/workflow-requests/'.$requestId);
    }
}
