<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\BackendSession;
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

    protected string $description = '自分の休暇申請の一覧を取得する。kind で種別を選ぶ(省略時は paid)。'.
        'paid: 有給の申請。特別休暇(special)・代休(compensatory)も同じ形で、新しい順(対象日の降順)に20件ずつ返し、応答のmetaにページ情報が入る。'.
        'shift_swap: 振替休日の申請。全件を新しい順(対象日の降順)で返す。各申請は status(submitted / approved / returned / cancelled)、target_date、reason、submitted_at などを持つ。'.
        'paid・special・compensatory の各申請は、dates(申請した日の一覧。昇順。期間・複数日の申請は2日以上)、requested_days(日数)、target_date(dates の最初の日)、cancellation(承認済みの休暇の取消の申請の最新。無ければnull)を持つ。'.
        'status が returned の申請では、is_rejection=true は承認者が却下した場合(差戻しと同じく、直して新しい申請として出し直せる)。'.
        'この会社で振替休日の申請が使えない場合は一覧を取らず、その旨の案内を返す。残日数は get_my_leave_balance。';

    /**
     * kind => [backendの一覧のパス, 必要なFeature, 案内で使う名称]。
     * paid・special・compensatory は休暇の申請(paid_leave.requests)、shift_swap は振替休日(workflow.requests)。
     */
    private const KINDS = [
        'paid' => ['/paid-leave/requests/mine', 'paid_leave.requests', '有給休暇の申請'],
        'special' => ['/special-leave/requests/mine', 'paid_leave.requests', '特別休暇の申請'],
        'compensatory' => ['/compensatory-leave/requests/mine', 'paid_leave.requests', '代休の申請'],
        'shift_swap' => ['/shift-swap/requests/mine', 'workflow.requests', '振替休日の申請'],
    ];

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()
                ->enum(array_keys(self::KINDS))
                ->description('申請の種別。paid(有給・省略時の既定)、special(特別休暇)、compensatory(代休)、shift_swap(振替休日)'),
        ];
    }

    public function requiredScopes(): array
    {
        return ['leave:self:read'];
    }

    protected function rules(): array
    {
        return [
            'kind' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::KINDS))],
        ];
    }

    protected function messages(): array
    {
        return [
            'kind.in' => 'kind は paid・special・compensatory・shift_swap のいずれかを指定してください',
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        [$path, $feature, $label] = self::KINDS[(string) ($request->get('kind') ?? 'paid')];

        // 持たない機能のAPIを呼ぶとbackendが403を返す(403では連携は失効しないが、ツールのエラーになるため)。呼ぶ前に /access/me の Feature で判定する。
        if (! app(BackendSession::class)->hasFeature($feature)) {
            return ['message' => "この会社では{$label}を利用できません。"];
        }

        return $client->get($path);
    }
}
