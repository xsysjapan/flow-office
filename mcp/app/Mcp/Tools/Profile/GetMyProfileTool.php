<?php

namespace App\Mcp\Tools\Profile;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class GetMyProfileTool extends FlowOfficeTool
{
    protected string $name = 'get_my_profile';

    protected string $description = '自分(このトークンを発行した本人)のプロフィール情報を取得する。';

    public function requiredScopes(): array
    {
        return ['profile:self:read'];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return $client->get('/auth/me');
    }
}
