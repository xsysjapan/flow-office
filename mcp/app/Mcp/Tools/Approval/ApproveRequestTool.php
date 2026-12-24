<?php

namespace App\Mcp\Tools\Approval;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Approval\DecideApprovalRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * 申請の承認(薄いアダプタ。業務の流れは App\UseCases\Approval\DecideApprovalRequest)。
 * 承認は取り消せない(原則13)ため IsDestructive を付けて直接公開する。一括承認は作らない。
 */
#[IsDestructive]
class ApproveRequestTool extends FlowOfficeTool
{
    protected string $name = 'approve_request';

    protected string $description = '申請を承認する。承認は取り消せません。利用者に内容を確認してから実行する。事前にget_approval_requestで状態を確認。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'request_id' => $schema->string()->format('uuid')->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['approvals:self:decide'];
    }

    /**
     * backendの機能(Feature)。POST /workflow-requests/{id}/approve の要件。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['workflow.requests'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。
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
        return (new DecideApprovalRequest($client))->approve((string) $request->get('request_id'));
    }
}
