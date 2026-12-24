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
 * 申請の却下(薄いアダプタ。業務の流れは App\UseCases\Approval\DecideApprovalRequest)。
 * 業務と連携した申請(休暇・勤怠等)はbackendが422で却下を拒否する。その場合は差戻しを使う。
 */
#[IsDestructive(false)]
class RejectRequestTool extends FlowOfficeTool
{
    protected string $name = 'reject_request';

    protected string $description = '申請を却下する(reason必須)。承認者本人のみ。業務と連携した申請(休暇・勤怠等)は却下できない(422)。'.
        'その場合は差戻し(return_request)を使う。却下の理由(reason)は利用者の言葉を使い、AIが作らない。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'request_id' => $schema->string()->format('uuid')->required(),
            'reason' => $schema->string()->required()->description('却下の理由(利用者の言葉)'),
        ];
    }

    public function requiredScopes(): array
    {
        return ['approvals:self:decide'];
    }

    /**
     * backendの機能(Feature)。POST /workflow-requests/{id}/reject の要件。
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
            'reason' => ['required', 'string'],
        ];
    }

    protected function messages(): array
    {
        return [
            'request_id.uuid' => 'request_idが不正です。list_pending_approvalsのidを指定してください',
            'reason.required' => '却下には理由(reason)が必要です',
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return (new DecideApprovalRequest($client))->reject((string) $request->get('request_id'), (string) $request->get('reason'));
    }
}
