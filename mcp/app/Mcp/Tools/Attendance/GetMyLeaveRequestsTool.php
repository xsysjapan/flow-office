<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class GetMyLeaveRequestsTool extends FlowOfficeTool
{
    protected string $name = 'get_my_leave_requests';

    protected string $description = '自分の有給申請一覧を取得する。新しい順(対象日の降順)に20件を返し、応答のmetaにページ情報が入る。各申請の dates は申請した日の一覧(昇順。期間・複数日の申請は2日以上)、requested_days は日数、target_date は dates の最初の日。cancellation は承認済みの休暇の取消の申請の最新(無ければnull。status は submitted / approved / returned / cancelled)。残日数は get_my_leave_balance。';

    public function requiredScopes(): array
    {
        return ['leave:self:read'];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return $client->get('/paid-leave/requests/mine');
    }
}
