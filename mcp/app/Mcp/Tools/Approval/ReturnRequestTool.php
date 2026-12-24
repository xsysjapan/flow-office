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
 * 申請の差戻し(薄いアダプタ。業務の流れは App\UseCases\Approval\DecideApprovalRequest)。
 */
#[IsDestructive(false)]
class ReturnRequestTool extends FlowOfficeTool
{
    protected string $name = 'return_request';

    protected string $description = '申請を差し戻す(comment必須)。承認者本人のみ。承認前にget_approval_requestで状態を確認する。'.
        '差戻しの理由(comment)は利用者の言葉を使い、AIが作らない。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'request_id' => $schema->string()->format('uuid')->required(),
            'comment' => $schema->string()->required()->description('差戻しの理由・コメント(利用者の言葉)'),
        ];
    }

    public function requiredScopes(): array
    {
        return ['approvals:self:decide'];
    }

    /**
     * backendの機能(Feature)。POST /workflow-requests/{id}/return の要件。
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
            'comment' => ['required', 'string'],
        ];
    }

    protected function messages(): array
    {
        return [
            'request_id.uuid' => 'request_idが不正です。list_pending_approvalsのidを指定してください',
            'comment.required' => '差戻しにはコメント(comment)が必要です',
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return (new DecideApprovalRequest($client))->return((string) $request->get('request_id'), (string) $request->get('comment'));
    }
}
