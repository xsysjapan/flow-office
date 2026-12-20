<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\ToolFailure;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class CancelMonthlyAttendanceSubmissionTool extends FlowOfficeTool
{
    protected string $name = 'cancel_monthly_attendance_submission';

    protected string $description = '月次勤怠の申請を取り消す。backendは現時点でこの取り消しAPIを実装していないため、'.
        '常にエラーを返す(将来のPhase6以降で対応予定)。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->integer()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:submit'];
    }

    protected function rules(): array
    {
        return [
            'draft_id' => ['required', 'integer'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        throw new ToolFailure(
            '月次申請の取り消しはbackendに未実装です。既存の差戻し(UC-A010、承認者操作)を'.
        '利用するか、管理者に問い合わせてください。'
        );
    }
}
