<?php

namespace App\Mcp\Tools\Leave;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\BackendSession;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Leave\CancelLeaveRequest;
use App\UseCases\Leave\LeaveKinds;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * 休暇の取消(kind別。薄いアダプタ。取消できるかどうかはbackendが判定する)。
 * backendの取消ルートには理由の入力項目が無いため、理由は受け付けない(変更セット 20261224-mcp-leave-requests 決定6)。
 */
#[IsDestructive(false)]
class CancelLeaveRequestTool extends FlowOfficeTool
{
    protected string $name = 'cancel_leave_request';

    protected string $description = '休暇の申請を取り消す(kind別。request_idはget_my_leave_requestsのid)。'.
        '取り消す前に利用者に確認する。承認済みで承認が必要な会社の休暇は、backendの応答に従う(取消申請はMCPでは行えない)。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(array_keys(LeaveKinds::PATHS))->required(),
            'request_id' => $schema->string()->format('uuid')->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['leave:self:create'];
    }

    protected function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(array_keys(LeaveKinds::PATHS))],
            'request_id' => ['required', 'uuid'],
        ];
    }

    protected function messages(): array
    {
        return [
            'kind.in' => 'kind は paid・special・compensatory・shift_swap のいずれかを指定してください',
            'request_id.uuid' => 'request_idが不正です。get_my_leave_requestsのidを指定してください',
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $kind = (string) $request->get('kind');

        if (! app(BackendSession::class)->hasFeature(LeaveKinds::FEATURES[$kind])) {
            return ['message' => 'この会社では'.LeaveKinds::LABELS[$kind].'を利用できません。'];
        }

        return (new CancelLeaveRequest($client))->handle($kind, (string) $request->get('request_id'));
    }
}
