<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class GetMyLeaveBalanceTool extends FlowOfficeTool
{
    protected string $name = 'get_my_leave_balance';

    protected string $description = '自分の有給の残日数を取得する。付与ごとの残日数と有効期限、合計残日数(total_remaining_days)を返す。有給の残日数を聞かれたらこれを使う。応答は backend の data(total_remaining_days と grants)をそのまま返す。';

    public function requiredScopes(): array
    {
        return ['leave:self:read'];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return $client->get('/paid-leave/balance/mine');
    }
}
