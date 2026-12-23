<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\BackendApiException;
use App\Mcp\Support\ToolFailure;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\MonthlyDraft\SubmitMonthlyAttendance;
use App\UseCases\Policy\ConfirmationPolicy;
use App\UseCases\Ports\DraftRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * 月次勤怠の申請(薄いアダプタ。業務の流れは App\UseCases\MonthlyDraft\SubmitMonthlyAttendance)。
 */
#[IsDestructive]
class SubmitMonthlyAttendanceTool extends FlowOfficeTool
{
    protected string $name = 'submit_monthly_attendance';

    protected string $description = '月次勤怠を申請する。ユーザーの明示的な指示があった場合にのみ呼び出すこと'.
        '(docs/26「月次申請」。ユーザーの指示なしに呼ばない)。'.
        'MCP_CONFIRM_SUBMITがdraft_confirmの場合のみ、未確認のAI推定値が残っていればmcp/側で拒否し、backend/へは送信しない。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->integer()->required(),
            'approver_user_id' => $schema->string()->nullable()->format('uuid')
                ->description('承認者のID(UUID)。`list_approver_candidates`で調べた候補のIDだけを使い、推測しない。承認不要の月は省略'),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:submit'];
    }

    /**
     * backendの機能(Feature)。このツールが呼ぶbackendルートの feature の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['attendance.timesheet'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。このツールが呼ぶbackendルートの permission の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredPermissions(): array
    {
        return ['attendance.update'];
    }

    protected function rules(): array
    {
        return [
            'draft_id' => ['required', 'integer'],
            'approver_user_id' => ['nullable', 'uuid'],
        ];
    }

    protected function messages(): array
    {
        return [
            'approver_user_id.uuid' => '承認者IDが不正です。`list_approver_candidates`で調べた候補のIDを指定してください',
        ];
    }

    /** 空文字の承認者IDは「承認者なし」(null)として扱う。 */
    protected function normalizeInput(array $input): array
    {
        if (($input['approver_user_id'] ?? null) === '') {
            $input['approver_user_id'] = null;
        }

        return $input;
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $usecase = new SubmitMonthlyAttendance($client, app(DraftRepository::class), app(ConfirmationPolicy::class));

        try {
            return $usecase->handle(
                (int) $user->getKey(),
                (int) $request->get('draft_id'),
                $request->get('approver_user_id'),
            );
        } catch (BackendApiException $e) {
            if ($e->status === 422 && self::rejectsApprover($e->body)) {
                throw new ToolFailure($e->getMessage().' 承認者は`list_approver_candidates`で調べた候補のIDから選び直してください。');
            }

            throw $e;
        }
    }

    /** backendの422(承認者の検証失敗)かどうか。errors.approver_user_id を持つ応答。 */
    private static function rejectsApprover(mixed $body): bool
    {
        return is_array($body) && is_array($body['errors'] ?? null) && array_key_exists('approver_user_id', $body['errors']);
    }
}
