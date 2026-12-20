<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class GetMyWorkScheduleTool extends FlowOfficeTool
{
    protected string $name = 'get_my_work_schedule';

    protected string $description = '指定した期間の自分の勤務予定(日別の勤務区分・休日区分)を取得する。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->required(),
            'to' => $schema->string()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['schedule:self:read'];
    }

    protected function rules(): array
    {
        return [
            'from' => ['required', 'string'],
            'to' => ['required', 'string'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $profile = $client->get('/auth/me');

        return $client->get('/employee-calendar-entries', [
            'user_id' => $profile['id'],
            'from' => $request->get('from'),
            'to' => $request->get('to'),
        ]);
    }
}
