<?php

namespace App\Mcp\Tools\Approval;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Approval\ListPendingApprovals;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * 自分が承認者の申請の一覧(薄いアダプタ。業務の流れは App\UseCases\Approval\ListPendingApprovals)。読み取り専用。
 */
#[IsReadOnly]
#[IsIdempotent]
class ListPendingApprovalsTool extends FlowOfficeTool
{
    protected string $name = 'list_pending_approvals';

    protected string $description = '自分が承認者の申請を一覧する(既定は承認待ち=submitted。新しい順。20件ずつ)。'.
        'metaにページ情報と状態ごとの件数。承認・差戻し・却下の前に使う。';

    /** @var string[] */
    private const STATUSES = ['submitted', 'approved', 'returned', 'cancelled', 'rejected', 'all'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(self::STATUSES)->nullable()->description('既定 submitted(承認待ち)。all は下書き以外すべて'),
            'year_month' => $schema->string()->nullable()->description('提出された年月(YYYY-MM)で絞る'),
            'per_page' => $schema->integer()->min(1)->max(100)->nullable()->description('1ページの件数(既定20)'),
            'page' => $schema->integer()->min(1)->nullable(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['approvals:self:read'];
    }

    /**
     * backendの機能(Feature)。GET /workflow-requests/to-approve の要件。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['workflow.requests'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。承認者の権限を持つ利用者にだけ一覧を出す。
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
            'status' => ['nullable', 'string', 'in:'.implode(',', self::STATUSES)],
            'year_month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    protected function messages(): array
    {
        return [
            'status.in' => 'status は submitted・approved・returned・cancelled・rejected・all のいずれかを指定してください',
            'year_month.regex' => 'year_month は YYYY-MM の形式で指定してください',
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $query = array_filter([
            'status' => $request->get('status'),
            'year_month' => $request->get('year_month'),
            'per_page' => $request->get('per_page') ?? 20,
            'page' => $request->get('page'),
        ], fn ($value) => $value !== null && $value !== '');

        return (new ListPendingApprovals($client))->handle($query);
    }
}
