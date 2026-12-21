<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * docs/26-usecases-monthly-import.md: 下書き・インポートセッションのデータはmcp/自身のDBに
 * 保持し、backend/には既存の読み取り系API・日次編集API・月次提出API・ステートレスな
 * 検証エンドポイントのみを呼び出す(専用の下書きテーブル・エンドポイントをbackend/に持たせない)。
 */
class MonthlyAttendanceDraftFlowTest extends TestCase
{
    use RefreshDatabase;

    private const SCOPES = [
        'report:self:import', 'attendance:self:read', 'attendance:self:draft',
        'attendance:self:update', 'attendance:self:validate', 'attendance:self:submit',
    ];

    /** 承認者のID(backendの社員IDはUUID文字列。list_approver_candidatesで調べた候補のID)。 */
    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    private const DIRECT = ['get_my_attendance_day', 'get_my_attendance_month', 'clock_in', 'clock_out',
        'submit_monthly_attendance', 'cancel_monthly_attendance_submission', 'delete_attendance_day_draft', 'apply_import_to_monthly_draft'];

    /** 直接公開のツールは tools/call、それ以外は遅延ロードの execute_tools 経由で呼ぶ。 */
    private function rawCall(string $name, array $arguments): TestResponse
    {
        $params = in_array($name, self::DIRECT, true)
            ? ['name' => $name, 'arguments' => (object) $arguments]
            : ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => $name, 'arguments' => (object) $arguments]]]];

        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params]);
    }

    /** @return array{0: bool, 1: string} [isError, text] */
    private function rawResult(string $name, array $arguments): array
    {
        $response = $this->rawCall($name, $arguments);
        $response->assertOk();
        $result = $this->rpcBody($response)['result'];
        if (in_array($name, self::DIRECT, true)) {
            return [(bool) ($result['isError'] ?? false), (string) $result['content'][0]['text']];
        }
        $inner = json_decode($result['content'][0]['text'], true)['results'][0];

        return [(bool) ($inner['isError'] ?? false), (string) $inner['content'][0]['text']];
    }

    private function callTool(string $name, array $arguments = []): array
    {
        [$isError, $text] = $this->rawResult($name, $arguments);
        $this->assertFalse($isError, $text);

        return json_decode($text, true);
    }

    public function test_the_full_import_to_submission_flow_only_touches_backend_via_existing_apis(): void
    {
        $scopes = [
            'report:self:import', 'attendance:self:read', 'attendance:self:draft',
            'attendance:self:update', 'attendance:self:validate', 'attendance:self:submit',
        ];
        $this->actingAsLinkedUser($scopes);

        $submitResponse = ContractFixtures::response('months_submit__with_approver', [1 => self::APPROVER]);

        Http::fake([
            '*/auth/me' => Http::response(['id' => 42, 'email' => 'yuto.nagano@xsys.co.jp', 'timezone' => 'Asia/Tokyo'], 200),
            '*/access/me' => Http::response(['features' => ['attendance', 'attendance.entry', 'attendance.timesheet'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => [...$scopes, 'profile:self:read']], 200),
            '*/attendance/import-preview' => Http::response([
                'items' => [
                    ['work_date' => '2026-11-01', 'existing' => null, 'differences' => []],
                ],
                'missing_dates' => [],
            ], 200),
            '*/attendance/months/2026-11' => Http::response(['days' => []], 200),
            '*/attendance/days' => Http::response(['id' => 501, 'work_date' => '2026-11-01'], 201),
            '*/attendance/months/2026-11/submit' => Http::response($submitResponse['body'], $submitResponse['status']),
        ]);

        $session = $this->callTool('create_attendance_import_session', ['target_month' => '2026-11']);
        $this->assertSame('created', $session['status']);

        $this->callTool('upload_attendance_import_data', [
            'session_id' => $session['id'],
            'days' => [
                ['date' => '2026-11-01', 'startTime' => '09:00', 'endTime' => '18:00', 'breaks' => []],
            ],
        ]);

        $previewed = $this->callTool('preview_attendance_import', ['session_id' => $session['id']]);
        $this->assertSame('previewed', $previewed['status']);
        $this->assertCount(1, $previewed['items']);

        $applied = $this->callTool('apply_import_to_monthly_draft', ['session_id' => $session['id']]);
        $this->assertSame('applied', $applied['session']['status']);
        $this->assertSame('ready_to_submit', $applied['draft']['status']);
        $this->assertSame([['date' => '2026-11-01', 'status' => 'ACCEPTED', 'errors' => []]], $applied['results']);

        $submitted = $this->callTool('submit_monthly_attendance', [
            'draft_id' => $applied['draft']['id'],
            'approver_user_id' => self::APPROVER,
        ]);
        $this->assertSame('submitted', $submitted['draft']['status']);

        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains((string) $request->url(), '/attendance/days'));
        // 提出の要求と応答は契約フィクスチャ(backend が実際に受け付けた形)と一致する。
        $submitRequest = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->first(fn ($request) => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/attendance/months/2026-11/submit'));
        $this->assertNotNull($submitRequest);
        ContractFixtures::assertRequestMatches($submitRequest, 'months_submit__with_approver');
    }

    public function test_submit_is_rejected_locally_when_an_important_ai_inferred_field_is_unconfirmed(): void
    {
        // 既定は direct(未確認チェックなし)。拒否の経路は draft_confirm を明示した場合に従来どおり働く。
        config(['mcp.confirmation.submit_monthly_attendance' => 'draft_confirm']);
        $applied = $this->applyDraftWithUnconfirmedAiField();

        [$isError, $text] = $this->rawResult('submit_monthly_attendance', ['draft_id' => $applied['draft']['id'], 'approver_user_id' => self::APPROVER]);

        $this->assertTrue($isError);
        $this->assertStringContainsString('AI_INFERRED_VALUE_UNCONFIRMED', $text);
        Http::assertNotSent(fn ($request) => str_contains((string) $request->url(), '/submit'));
    }

    public function test_submit_goes_through_with_an_unconfirmed_ai_inferred_field_under_the_default_direct_policy(): void
    {
        $applied = $this->applyDraftWithUnconfirmedAiField();

        $submitted = $this->callTool('submit_monthly_attendance', ['draft_id' => $applied['draft']['id'], 'approver_user_id' => self::APPROVER]);

        $this->assertSame('submitted', $submitted['draft']['status']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains((string) $request->url(), '/attendance/months/2026-11/submit'));
    }

    public function test_validate_then_submit_goes_through_with_an_unconfirmed_ai_inferred_field_under_the_default_direct_policy(): void
    {
        $applied = $this->applyDraftWithUnconfirmedAiField();
        $draftId = $applied['draft']['id'];

        $validated = $this->callTool('validate_monthly_attendance', ['draft_id' => $draftId]);
        $this->assertSame('ready_to_submit', $validated['draft']['status']);
        $this->assertNotEmpty($validated['unconfirmed_fields'], '未確認の項目は情報として返す');

        $submitted = $this->callTool('submit_monthly_attendance', ['draft_id' => $draftId, 'approver_user_id' => self::APPROVER]);

        $this->assertSame('submitted', $submitted['draft']['status']);
    }

    public function test_validate_keeps_the_draft_needs_review_under_draft_confirm_and_submit_stays_blocked(): void
    {
        config(['mcp.confirmation.submit_monthly_attendance' => 'draft_confirm']);
        $applied = $this->applyDraftWithUnconfirmedAiField();
        $draftId = $applied['draft']['id'];

        $validated = $this->callTool('validate_monthly_attendance', ['draft_id' => $draftId]);
        $this->assertSame('needs_review', $validated['draft']['status']);

        [$isError, $text] = $this->rawResult('submit_monthly_attendance', ['draft_id' => $draftId, 'approver_user_id' => self::APPROVER]);
        $this->assertTrue($isError);
        $this->assertStringContainsString('AI_INFERRED_VALUE_UNCONFIRMED', $text);
    }

    /** 未確認のAI推定値(差異あり・ユーザー未確認)が残る下書きを作り、適用結果を返す。 */
    private function applyDraftWithUnconfirmedAiField(): array
    {
        $scopes = [
            'report:self:import', 'attendance:self:read', 'attendance:self:draft',
            'attendance:self:update', 'attendance:self:validate', 'attendance:self:submit',
        ];
        $this->actingAsLinkedUser($scopes);

        Http::fake([
            '*/auth/me' => Http::response(['id' => 42, 'email' => 'yuto.nagano@xsys.co.jp', 'timezone' => 'Asia/Tokyo'], 200),
            '*/access/me' => Http::response(['features' => ['attendance', 'attendance.entry', 'attendance.timesheet'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => [...$scopes, 'profile:self:read']], 200),
            '*/attendance/import-preview' => Http::response([
                'items' => [
                    [
                        'work_date' => '2026-11-01',
                        'existing' => ['id' => 10, 'start_time' => '09:30', 'end_time' => '18:00', 'breaks' => [], 'locked' => false],
                        'differences' => [['code' => 'START_TIME_DIFF', 'severity' => 'warning', 'message' => '差異']],
                    ],
                ],
                'missing_dates' => [],
            ], 200),
            '*/attendance/months/2026-11' => Http::response(['days' => [['id' => 10, 'work_date' => '2026-11-01']]], 200),
            '*/attendance/days/10' => Http::response(['id' => 10, 'work_date' => '2026-11-01'], 200),
            '*/attendance/months/2026-11/submit' => Http::response(['id' => 900, 'status' => 'submitted'], 200),
        ]);

        $session = $this->callTool('create_attendance_import_session', ['target_month' => '2026-11']);
        $this->callTool('upload_attendance_import_data', [
            'session_id' => $session['id'],
            'days' => [
                ['date' => '2026-11-01', 'startTime' => '09:00', 'endTime' => '18:00', 'breaks' => []],
            ],
        ]);
        $this->callTool('preview_attendance_import', ['session_id' => $session['id']]);

        return $this->callTool('apply_import_to_monthly_draft', ['session_id' => $session['id']]);
    }
}
