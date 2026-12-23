<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\BackendSession;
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

    protected string $description = '自分の休暇の残数を取得する(有給・特別休暇・代休)。応答は paid(有給: total_remaining_days と付与ごとの grants)、special(特別休暇: 種別ごとの配列。各要素に type_name・total_remaining_days・grants)、compensatory(代休: total_remaining_days と total_remaining_minutes と grants)。各付与には残日数と有効期限(expires_on)があり、期限切れの付与は含まれない。代休の仮付与(is_provisional=true)は月次勤怠を提出するまで確定しない付与で、compensatory の provisional_remaining_days・provisional_remaining_minutes が仮付与の残。compensatory の total_remaining_days・total_remaining_minutes と provisional_remaining_* は、未充当の代休を差し引いた値。unallocated_days・unallocated_minutes は、付与へ充当されていない代休の合計(休日出勤の付与が仮付与で未確定のため、または申請中のため)で、月次勤怠を提出して付与が確定すると充当される。代休を取りたいが残数が足りないと聞かれたら、仮付与と未充当の両方を踏まえて説明する(仮付与の残と未充当が残数を減らしている分を分けて伝える)。合計はbackendが計算した値をそのまま返す。有給・特別休暇・代休の残日数や残数を聞かれたらこれを使う。';

    /** backendの休暇残数(GET /leave/balance/mine)の機能(Feature)。持たない会社では呼ばない。 */
    private const FEATURE = 'paid_leave.requests';

    public function requiredScopes(): array
    {
        return ['leave:self:read'];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        if (! app(BackendSession::class)->hasFeature(self::FEATURE)) {
            return ['message' => 'この会社では休暇の残数を利用できません。'];
        }

        return $client->get('/leave/balance/mine');
    }
}
