<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Contracts\Tool;
use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\ToolResult;

class GetMyLeaveRequestsTool implements Tool
{
    public function name(): string
    {
        return 'get_my_leave_requests';
    }

    public function description(): string
    {
        return '自分の有給申請一覧を取得する。新しい順(対象日の降順)に20件を返し、応答のmetaにページ情報が入る。各申請の dates は申請した日の一覧(昇順。期間・複数日の申請は2日以上)、requested_days は日数、target_date は dates の最初の日。cancellation は承認済みの休暇の取消の申請の最新(無ければnull。status は submitted / approved / returned / cancelled)。';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass, 'additionalProperties' => false];
    }

    public function requiredScopes(): array
    {
        return ['leave:self:read'];
    }

    public function handle(array $arguments, BackendApiClient $client): array
    {
        return ToolResult::run(fn () => $client->get('/paid-leave/requests/mine'));
    }
}
