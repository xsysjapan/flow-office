<?php

namespace App\Mcp\Tools\Approval;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Approval\ListApproverCandidates;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * 承認者候補の検索(薄いアダプタ。業務の流れは App\UseCases\Approval\ListApproverCandidates)。
 */
#[IsReadOnly]
#[IsIdempotent]
class ListApproverCandidatesTool extends FlowOfficeTool
{
    protected string $name = 'list_approver_candidates';

    protected string $description = '承認者の候補を氏名・所属で検索する。提出前に承認者を選ぶときに使い、IDを推測しない';

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->min(1)->max(100)->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['approver:search'];
    }

    protected function rules(): array
    {
        return [
            'query' => ['required', 'string', 'min:1', 'max:100'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return (new ListApproverCandidates($client))->handle((string) $request->get('query'));
    }
}
