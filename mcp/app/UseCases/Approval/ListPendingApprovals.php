<?php

namespace App\UseCases\Approval;

use App\UseCases\Ports\BackendPort;

/**
 * 自分が承認者の申請の一覧(GET /workflow-requests/to-approve)。応答の data と meta(ページ情報・件数)をそのまま返す。
 * 承認者本人の申請だけをbackendが返す。
 */
class ListPendingApprovals
{
    public function __construct(private readonly BackendPort $backend) {}

    /**
     * @param  array<string, mixed>  $query  status・year_month・per_page・page(指定したものだけ送る)
     */
    public function handle(array $query): mixed
    {
        return $this->backend->get('/workflow-requests/to-approve', $query);
    }
}
