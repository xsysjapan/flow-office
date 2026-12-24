<?php

namespace App\Mcp\Tools\Approval;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Approval\GetApprovalRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * 申請の詳細(薄いアダプタ。業務の流れは App\UseCases\Approval\GetApprovalRequest)。読み取り専用。
 * 承認・差戻し・却下の前に、状態(承認待ちか)を確かめるために使う。
 */
#[IsReadOnly]
#[IsIdempotent]
class GetApprovalRequestTool extends FlowOfficeTool
{
    protected string $name = 'get_approval_request';

    protected string $description = '申請の詳細(状態・申請者・内容・履歴)を取得する。承認・差戻し・却下の前に、まずこれで状態を確認する(request_idはlist_pending_approvalsのid)。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'request_id' => $schema->string()->format('uuid')->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['approvals:self:read'];
    }

    /**
     * backendの機能(Feature)。GET /workflow-requests/{id} の要件。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['workflow.requests'];
    }

    /**
     * backendの権限(Permission)。GET /workflow-requests/{id} 自体は権限を要求しないが、決裁できる承認者だけに出す
     * (変更セット 20261224-mcp-approvals 決定3。ToolRouteRequirementsTest で例外として記録する)。
     *
     * @return string[]
     */
    public function requiredPermissions(): array
    {
        return ['approval.execute'];
    }

    protected function rules(): array
    {
        return [
            'request_id' => ['required', 'uuid'],
        ];
    }

    protected function messages(): array
    {
        return [
            'request_id.uuid' => 'request_idが不正です。list_pending_approvalsのidを指定してください',
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return (new GetApprovalRequest($client))->handle((string) $request->get('request_id'));
    }
}
