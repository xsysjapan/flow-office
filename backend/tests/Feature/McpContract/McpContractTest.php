<?php

namespace Tests\Feature\McpContract;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\DisableIntegration;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\UserManagement\Aggregates\UserAggregate;
use App\Http\Middleware\EnsureRouteFeatureAccess;
use App\Models\ApplicationIntegration;
use App\Models\CompanyCalendar;
use App\Models\EmployeeCalendarEntry;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use ReflectionClass;
use ReflectionMethod;
use Tests\Feature\ShiftSwap\ShiftSwapScheduleHelpers;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\Support\McpContract\ContractRecorder;
use Tests\TestCase;

/**
 * MCP(mcp/)が呼ぶbackendのAPIの実応答を契約フィクスチャ(backend/tests/Contracts/mcp/*.json)へ記録し、
 * 照合する。限定トークンは連携登録(POST /api/users/me/integrations)で発行する実物のトークンを使う。
 *
 * フィクスチャの生成: `UPDATE_CONTRACTS=1 php artisan test --filter=McpContract`
 * 照合のみ(CI): `php artisan test --filter=McpContract`(未生成・不一致は失敗する)。
 * 生成したJSONは差分をレビューしてコミットする。値を手で編集しない。
 *
 * 各テストは「リクエストを1つ作る → そのまま送る → 同じリクエストと応答をフィクスチャへ渡す」の順で書く
 * (記録する内容と実際に送った内容を分けない)。
 */
class McpContractTest extends TestCase
{
    use CreatesSpecialLeaveTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;
    use ShiftSwapScheduleHelpers;

    private const NOW = '2026-11-20 09:00:00';

    private const MONTH = '2026-11';

    protected function setUp(): void
    {
        parent::setUp();
        // 契約は環境(APP_DEBUG)に依らず同じ応答にする。デバッグ時はエラー応答にexception/file/lineが入るため固定する。
        config(['app.debug' => false]);
        Carbon::setTestNow(Carbon::parse(self::NOW, 'Asia/Tokyo'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function recorder(): ContractRecorder
    {
        return ContractRecorder::fromEnvironment();
    }

    /**
     * 連携登録と同じ手順で限定トークンを発行する(画面の承認後にMCPが受け取るトークンと同じ作り方)。
     *
     * @param  array<int, string>  $scopes
     */
    private function issueToken(User $user, array $scopes): string
    {
        $token = $this->actingAs($user)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::MCP_CLIENT,
            'client_name' => 'Claude',
            'purpose' => '契約テスト',
            'scopes' => $scopes,
        ])->assertCreated()->json('token');

        // actingAs()で残った認証状態を消し、以降はBearerトークンだけで呼ぶ。
        $this->app['auth']->forgetGuards();

        return $token;
    }

    /**
     * @param  array{method: string, path: string, query?: array<string, string>, body?: array<string, mixed>}  $request
     */
    private function send(string $token, array $request): TestResponse
    {
        $query = $request['query'] ?? [];
        $url = '/api'.$request['path'].($query === [] ? '' : '?'.http_build_query($query));

        $client = $this->withToken($token);

        return match ($request['method']) {
            'GET' => $client->getJson($url),
            'POST' => $client->postJson($url, $request['body'] ?? []),
        };
    }

    /**
     * @param  array{method: string, path: string, query?: array<string, string>, body?: array<string, mixed>}  $request
     */
    private function record(string $name, array $request, TestResponse $response): void
    {
        $this->recorder()->assertContract($name, $request, [
            'status' => $response->getStatusCode(),
            'body' => $response->json(),
        ]);
    }

    /** 承認者候補(承認権限を持つ社員)と、申請者(提出する社員)を作る。 */
    private function approverAndApplicant(): array
    {
        $approver = User::factory()->create([
            'name' => '承認 太郎',
            'email' => 'taro.approver@example.test',
            'department' => '経理部',
            'job_title' => '課長',
        ]);
        $this->grantApprovalPermission($approver, 'global');

        $applicant = User::factory()->create([
            'name' => '申請 花子',
            'email' => 'hanako.applicant@example.test',
            'department' => '営業部',
            'job_title' => '主任',
        ]);

        return [$approver, $applicant];
    }

    /** 承認者候補の検索(approver:searchの限定トークン)の要求。MCPが送るクエリと同じ形。 */
    private function approverSearch(string $query): array
    {
        return [
            'method' => 'GET',
            'path' => '/users/search',
            'query' => [
                'q' => $query,
                'permission' => 'approval.execute',
                'matches_any_scope' => '1',
                'per_page' => '20',
            ],
            'body' => [],
        ];
    }

    private function submitMonth(?string $approverUserId): array
    {
        return [
            'method' => 'POST',
            'path' => '/attendance/months/'.self::MONTH.'/submit',
            'query' => [],
            'body' => $approverUserId === null ? [] : ['approver_user_id' => $approverUserId],
        ];
    }

    public function test_users_search__approver_found(): void
    {
        [$approver, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::APPROVER_SEARCH]);

        $request = $this->approverSearch('太郎');
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('users_search__approver_found', $request, $response);
    }

    public function test_users_search__multiple_same_name(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        // 同姓同名で所属の異なる承認者候補が2名いる(承認者候補の検索で両方が返る)。
        $this->createApprover([
            'name' => '田中 太郎',
            'email' => 'taro.tanaka.sales@example.test',
            'department' => '営業部',
            'job_title' => '課長',
        ]);
        $this->createApprover([
            'name' => '田中 太郎',
            'email' => 'taro.tanaka.dev@example.test',
            'department' => '開発部',
            'job_title' => '主任',
        ]);
        $token = $this->issueToken($applicant, [IntegrationScopeType::APPROVER_SEARCH]);

        $request = $this->approverSearch('田中');
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('users_search__multiple_same_name', $request, $response);
    }

    public function test_users_search__no_match(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::APPROVER_SEARCH]);

        $request = $this->approverSearch('該当なし');
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('users_search__no_match', $request, $response);
    }

    public function test_users_search__scope_denied(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        // approver:searchを持たない限定トークン(他の連携スコープだけ)。
        $token = $this->issueToken($applicant, [IntegrationScopeType::ATTENDANCE_SELF_READ]);

        $request = $this->approverSearch('太郎');
        $response = $this->send($token, $request);

        $response->assertForbidden();
        $this->record('users_search__scope_denied', $request, $response);
    }

    public function test_months_submit__with_approver(): void
    {
        [$approver, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::ATTENDANCE_SELF_SUBMIT]);

        $request = $this->submitMonth($approver->id);
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('months_submit__with_approver', $request, $response);
    }

    public function test_months_submit__approval_not_required(): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => false]);
        [, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::ATTENDANCE_SELF_SUBMIT]);

        // 承認不要設定の月は承認者なしで提出できる(承認者を送らない)。
        $request = $this->submitMonth(null);
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('months_submit__approval_not_required', $request, $response);
    }

    public function test_months_submit__self_approval_without_permission(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::ATTENDANCE_SELF_SUBMIT]);
        // 連携登録時のactingAs()が付けた承認タスクの基準割当を外し、承認権限のない申請者にする。
        $this->revokeApprovalBaseline($applicant);

        $request = $this->submitMonth($applicant->id);
        $response = $this->send($token, $request);

        $response->assertStatus(422);
        $this->record('months_submit__self_approval_without_permission', $request, $response);
    }

    public function test_months_submit__approver_lacks_permission(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        // 承認権限のない社員を承認者に指定する(承認者候補の検索には出ない社員)。
        $approver = User::factory()->create(['name' => '権限 次郎', 'email' => 'jiro.no-permission@example.test']);
        $token = $this->issueToken($applicant, [IntegrationScopeType::ATTENDANCE_SELF_SUBMIT]);

        $request = $this->submitMonth($approver->id);
        $response = $this->send($token, $request);

        $response->assertStatus(422);
        $this->record('months_submit__approver_lacks_permission', $request, $response);
    }

    public function test_months_submit__already_submitted(): void
    {
        [$approver, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::ATTENDANCE_SELF_SUBMIT]);
        $this->send($token, $this->submitMonth($approver->id))->assertOk();

        // 同じ月の二度目の提出は、実際の応答コードをそのまま記録する。
        $request = $this->submitMonth($approver->id);
        $response = $this->send($token, $request);

        $this->record('months_submit__already_submitted', $request, $response);
    }

    public function test_access_me__limited_token(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        // 連携登録が必ず付与するprofile:self:readだけを持つ限定トークン(MCPの実行時確認と同じ呼び方)。
        $token = $this->issueToken($applicant, [IntegrationScopeType::PROFILE_SELF_READ]);

        $request = ['method' => 'GET', 'path' => '/access/me', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('access_me__limited_token', $request, $response);
    }

    /**
     * 退職などでアカウントが利用できなくなった利用者の連携トークン。backendはアカウント状態で403を返し、
     * 本文に error_code=account_inactive を含める(MCPはこの403だけで連携を失効させる)。
     */
    public function test_access_me__account_inactive(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        // 先に退職させる(退職はユーザー管理のイベントで発行する)。退職時の同期Reactorは既存の連携を失効させるため、
        // 退職後に発行した連携トークンだけが残り、アカウントの状態で403に拒否される(失効済みトークンの401とは別の経路)。
        UserAggregate::retrieve($applicant->id)
            ->updateProfile(['account_status' => 'active'], ['account_status' => 'retired'], $applicant->id)
            ->persist();
        // 退職済みユーザーはHTTPの連携登録がアカウント状態で拒否されるため、連携登録コマンド(コントローラーと同じ入力)で発行する。
        $token = app(CommandBus::class)->dispatch(new RegisterIntegration(
            ownerUserId: $applicant->id,
            clientType: IntegrationClientType::MCP_CLIENT,
            clientName: 'Claude',
            purpose: '契約テスト',
            scopes: [IntegrationScopeType::PROFILE_SELF_READ],
            registeredByUserId: $applicant->id,
        ))['plainTextToken'];

        $request = ['method' => 'GET', 'path' => '/access/me', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertForbidden()->assertJsonPath('error_code', 'account_inactive');
        $this->record('access_me__account_inactive', $request, $response);
    }

    /**
     * 利用者が連携を無効化したときの連携トークン(changeset 20261224-integration-disable-enable-delete 決定5・6)。
     * backendは403・error_code=integration_disabledで拒否する。MCPはこの応答で連携を失効させない(無効化は失効ではない)。
     */
    public function test_access_me__integration_disabled(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::PROFILE_SELF_READ]);
        $integrationId = ApplicationIntegration::query()->where('owner_user_id', $applicant->id)->value('id');
        app(CommandBus::class)->dispatch(new DisableIntegration(integrationId: $integrationId, disabledByUserId: $applicant->id));

        $request = ['method' => 'GET', 'path' => '/access/me', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertForbidden()->assertJsonPath('error_code', 'integration_disabled');
        $this->record('access_me__integration_disabled', $request, $response);
    }

    /**
     * 管理者がOAuth2クライアントをブロックしたとき(changeset 20261227-oauth-client-trust 仕様確定事項A.10)。
     * backendは403・error_code=client_blockedで拒否する(integration_disabledと同じ形。ブロックが優先)。
     * MCPはこの応答で連携を失効させない。
     */
    public function test_access_me__client_blocked(): void
    {
        [$approver, $applicant] = $this->approverAndApplicant();
        $admin = User::factory()->create();
        $this->assignRole($admin, \App\Models\Role::query()->firstOrCreate(['code' => \App\Models\Role::ADMIN], ['name' => 'Admin']));
        $result = app(CommandBus::class)->dispatch(new \App\Domain\Integration\Commands\RegisterIntegration(
            ownerUserId: $applicant->id,
            clientType: IntegrationClientType::MCP_CLIENT,
            clientName: 'Claude',
            purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ],
            registeredByUserId: $applicant->id,
            operationRoute: 'mcp',
            clientId: 'contract-client',
            preRegistered: false,
            claimScopes: [IntegrationScopeType::PROFILE_SELF_READ],
        ));
        $token = $result['plainTextToken'];
        app(CommandBus::class)->dispatch(new \App\Domain\Integration\Commands\BlockOAuthClient(
            clientId: 'contract-client',
            changedByUserId: $admin->id,
            context: new \App\Domain\Integration\Support\OAuthClientContext('Claude', [], false),
        ));
        app(CommandBus::class)->dispatch(new \App\Domain\Integration\Commands\ChangeOAuthClientRefreshPolicy(
            clientId: 'contract-client',
            refreshTokenPolicy: 'reuse',
            changedByUserId: $admin->id,
            context: new \App\Domain\Integration\Support\OAuthClientContext('Claude', [], false),
        ));
        $this->app['auth']->forgetGuards();

        $request = ['method' => 'GET', 'path' => '/access/me', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        // ブロック中もリフレッシュトークンの更新方式(reuse)は変わらず、本文に載る(mcpのリフレッシュが読む)。
        $response->assertForbidden()->assertJsonPath('error_code', 'client_blocked')->assertJsonPath('refresh_token_policy', 'reuse');
        $this->record('access_me__client_blocked', $request, $response);
    }

    /**
     * MCPが呼ぶbackendルート。キーは "METHOD パステンプレート"(ルート定義の実際のパラメータ名で書く)。
     * 要件はルート定義のミドルウェアとEnsureRouteFeatureAccess::featureForの実際の戻りから作る(手書きしない)。
     */
    private const MCP_CALLED_ROUTES = [
        'GET /attendance/months/{yearMonth}',
        'POST /attendance/months/{yearMonth}/submit',
        'GET /attendance-punches',
        'POST /attendance/clock-in',
        'POST /attendance/clock-out',
        'POST /attendance/break/start',
        'POST /attendance/break/end',
        // 時刻指定の打刻・訂正・削除(mcp: punched_at指定の打刻、correct_attendance_punch、delete_attendance_punch)。
        'POST /attendance-punches',
        'PUT /attendance-punches/{attendancePunch}',
        'DELETE /attendance-punches/{attendancePunch}',
        // 承認(mcp: list_pending_approvals・get_approval_request・approve_request・return_request・reject_request)。
        'GET /workflow-requests/to-approve',
        'GET /workflow-requests/{workflowRequest}',
        'POST /workflow-requests/{workflowRequest}/approve',
        'POST /workflow-requests/{workflowRequest}/return',
        'POST /workflow-requests/{workflowRequest}/reject',
        'POST /attendance/days',
        'PUT /attendance/days/{attendanceDay}',
        'DELETE /attendance/days/{attendanceDay}',
        'POST /attendance/import-preview',
        'GET /users/search',
        'GET /auth/me',
        'GET /access/me',
        'GET /me/overview',
        'GET /employee-calendar-entries',
        'GET /leave/balance/mine',
    ];

    /** MCPが呼ぶルートの要件(feature・permission・ability)を契約フィクスチャとして照合する(生成: UPDATE_CONTRACTS=1)。 */
    public function test_tool_route_requirements(): void
    {
        $requirements = $this->toolRouteRequirements();
        $this->assertCount(count(self::MCP_CALLED_ROUTES), $requirements);
        $this->recorder()->assertFixture('tool_route_requirements', $requirements);
    }

    public function test_clock_in__ok(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::ATTENDANCE_SELF_CLOCK]);

        $request = ['method' => 'POST', 'path' => '/attendance/clock-in', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertSuccessful();
        $this->record('clock_in__ok', $request, $response);
    }

    public function test_clock_in__already_clocked_in(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::ATTENDANCE_SELF_CLOCK]);
        $request = ['method' => 'POST', 'path' => '/attendance/clock-in', 'query' => [], 'body' => []];
        $this->send($token, $request)->assertSuccessful();

        // 出勤中の二度目の出勤は、実際の応答コードをそのまま記録する。
        $response = $this->send($token, $request);

        $this->record('clock_in__already_clocked_in', $request, $response);
    }

    /** MCPのget_my_work_schedule・get_my_calendarが呼ぶ本人の勤務予定(schedule:self:readの限定トークン)。 */
    public function test_employee_calendar_entries__limited_token(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::SCHEDULE_SELF_READ]);

        $request = [
            'method' => 'GET',
            'path' => '/employee-calendar-entries',
            'query' => [
                'user_id' => $applicant->id,
                'from' => '2026-11-01',
                'to' => '2026-11-03',
            ],
            'body' => [],
        ];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('employee_calendar_entries__limited_token', $request, $response);
    }

    /** MCPのget_my_leave_balanceが呼ぶ本人の休暇残数(有給・特別休暇・代休。leave:self:readの限定トークン)。 */
    public function test_leave_balance__limited_token(): void
    {
        [$approver, $applicant] = $this->approverAndApplicant();
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $this->actingAs($hr)->postJson('/api/paid-leave/grants', [
            'user_id' => $applicant->id,
            'granted_on' => '2026-07-01',
            'expires_on' => '2028-06-30',
            'granted_days' => 10,
            'grant_reason' => '契約テスト',
        ])->assertCreated();
        // 代休: 確定の付与1件(2026-10の休日出勤を提出して確定)+ 仮の付与1件(2026-11の休日出勤。月次は未提出)。
        SystemSetting::current()->update([
            'compensatory_leave_enabled' => true,
            'compensatory_leave_unit' => 'daily',
            'compensatory_leave_valid_days' => null,
        ]);
        $workStyle = $this->createContractWorkStyle($applicant);
        $this->createContractCompanyHoliday($applicant, $workStyle, '2026-10-10');
        $this->actingAs($applicant)->postJson('/api/attendance/days', [
            'user_id' => $applicant->id,
            'work_date' => '2026-10-10',
            'actual_start_at' => '2026-10-10T09:00:00+09:00',
            'actual_end_at' => '2026-10-10T17:00:00+09:00',
            'breaks' => [['start' => '2026-10-10T12:00:00+09:00', 'end' => '2026-10-10T13:00:00+09:00']],
            'reason' => '休日出勤',
        ])->assertCreated();
        $this->actingAs($applicant)->postJson('/api/attendance/months/2026-10/submit', [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();
        $this->createContractCompanyHoliday($applicant, $workStyle, '2026-11-08');
        $this->actingAs($applicant)->postJson('/api/attendance/days', [
            'user_id' => $applicant->id,
            'work_date' => '2026-11-08',
            'actual_start_at' => '2026-11-08T09:00:00+09:00',
            'actual_end_at' => '2026-11-08T17:00:00+09:00',
            'breaks' => [['start' => '2026-11-08T12:00:00+09:00', 'end' => '2026-11-08T13:00:00+09:00']],
            'reason' => '休日出勤',
        ])->assertCreated();
        $token = $this->issueToken($applicant, [IntegrationScopeType::LEAVE_SELF_READ]);

        $request = ['method' => 'GET', 'path' => '/leave/balance/mine', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('leave_balance__limited_token', $request, $response);
    }

    /** MCPのget_my_leave_requests(kind=paid)が呼ぶ本人の有給申請一覧。申請1件以上の状態で記録する。 */
    public function test_leave_requests_paid__limited_token(): void
    {
        [$approver, $applicant] = $this->approverAndApplicant();
        $this->grantPaidLeave($applicant);
        $workStyle = $this->createContractWorkStyle($applicant);
        $this->createContractWorkingDay($applicant, $workStyle, '2026-11-24');
        $this->actingAs($applicant)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-11-24',
            'leave_type' => 'full',
            'approver_user_id' => $approver->id,
            'reason' => '私用のため',
        ])->assertCreated();
        $token = $this->issueToken($applicant, [IntegrationScopeType::LEAVE_SELF_READ]);

        $request = ['method' => 'GET', 'path' => '/paid-leave/requests/mine', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('leave_requests_paid__limited_token', $request, $response);
    }

    /** MCPのget_my_leave_requests(kind=special)が呼ぶ本人の特別休暇申請一覧。申請1件以上の状態で記録する。 */
    public function test_leave_requests_special__limited_token(): void
    {
        [$approver, $applicant] = $this->approverAndApplicant();
        // 付与を要しない種別(忌引など)にして、付与の前提を省く。
        $type = $this->createSpecialLeaveType(['name' => '忌引', 'is_active' => true, 'requires_grant' => false]);
        $workStyle = $this->createContractWorkStyle($applicant);
        $this->createContractWorkingDay($applicant, $workStyle, '2026-11-25');
        $this->actingAs($applicant)->postJson('/api/special-leave/requests/workflow', [
            'special_leave_type_id' => $type->id,
            'target_date' => '2026-11-25',
            'leave_type' => 'full',
            'approver_user_id' => $approver->id,
            'reason' => '忌引のため',
        ])->assertCreated();
        $token = $this->issueToken($applicant, [IntegrationScopeType::LEAVE_SELF_READ]);

        $request = ['method' => 'GET', 'path' => '/special-leave/requests/mine', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('leave_requests_special__limited_token', $request, $response);
    }

    /** MCPのget_my_leave_requests(kind=compensatory)が呼ぶ本人の代休申請一覧。申請1件以上の状態で記録する。 */
    public function test_leave_requests_compensatory__limited_token(): void
    {
        [$approver, $applicant] = $this->approverAndApplicant();
        SystemSetting::current()->update([
            'compensatory_leave_enabled' => true,
            'compensatory_leave_unit' => 'daily',
            'compensatory_leave_valid_days' => null,
        ]);
        $workStyle = $this->createContractWorkStyle($applicant);

        // 休日出勤(2026-10-10)を記録し、2026-10を提出して代休の付与を確定させる。
        $this->createContractCompanyHoliday($applicant, $workStyle, '2026-10-10');
        $this->actingAs($applicant)->postJson('/api/attendance/days', [
            'user_id' => $applicant->id,
            'work_date' => '2026-10-10',
            'actual_start_at' => '2026-10-10T09:00:00+09:00',
            'actual_end_at' => '2026-10-10T17:00:00+09:00',
            'breaks' => [['start' => '2026-10-10T12:00:00+09:00', 'end' => '2026-10-10T13:00:00+09:00']],
            'reason' => '休日出勤',
        ])->assertCreated();
        $this->actingAs($applicant)->postJson('/api/attendance/months/2026-10/submit', [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();

        $this->createContractWorkingDay($applicant, $workStyle, '2026-11-24');
        $this->actingAs($applicant)->postJson('/api/compensatory-leave/requests/workflow', [
            'target_date' => '2026-11-24',
            'leave_type' => 'full',
            'approver_user_id' => $approver->id,
            'reason' => '代休消化',
        ])->assertCreated();
        $token = $this->issueToken($applicant, [IntegrationScopeType::LEAVE_SELF_READ]);

        $request = ['method' => 'GET', 'path' => '/compensatory-leave/requests/mine', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('leave_requests_compensatory__limited_token', $request, $response);
    }

    /** MCPのget_my_leave_requests(kind=shift_swap)が呼ぶ本人の振替休日申請一覧。申請1件以上の状態で記録する。 */
    public function test_leave_requests_shift_swap__limited_token(): void
    {
        [$approver, $applicant] = $this->approverAndApplicant();
        $workStyle = $this->swapWorkStyle();
        $this->swapWeek($applicant, $workStyle);
        $this->requestSwap($applicant, $approver, '2026-08-12', '2026-08-16');
        $token = $this->issueToken($applicant, [IntegrationScopeType::LEAVE_SELF_READ]);

        $request = ['method' => 'GET', 'path' => '/shift-swap/requests/mine', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('leave_requests_shift_swap__limited_token', $request, $response);
    }

    /** MCPのget_my_overviewが呼ぶ自分の情報の総合(許可のある全ブロック。leave・notifications・tasksのscopeを含む限定トークン)。 */
    public function test_my_overview__limited_token(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [
            IntegrationScopeType::PROFILE_SELF_READ,
            IntegrationScopeType::ATTENDANCE_SELF_READ,
            IntegrationScopeType::LEAVE_SELF_READ,
            IntegrationScopeType::NOTIFICATIONS_SELF_READ,
            IntegrationScopeType::TASKS_SELF_READ,
        ]);

        $request = ['method' => 'GET', 'path' => '/me/overview', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('my_overview__limited_token', $request, $response);
    }

    /** 連携登録が必ず付与するprofile:self:readだけの限定トークン。許可の無いブロックは省かれ blocks_unavailable に入る(403にならない)。 */
    public function test_my_overview__profile_only_token(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        $token = $this->issueToken($applicant, [IntegrationScopeType::PROFILE_SELF_READ]);

        $request = ['method' => 'GET', 'path' => '/me/overview', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->assertSame(['profile', 'blocks_unavailable'], array_keys($response->json('data')));
        $this->record('my_overview__profile_only_token', $request, $response);
    }

    /** 有給を付与する(人事担当者が付与する。申請の前提)。 */
    private function grantPaidLeave(User $applicant): void
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $this->actingAs($hr)->postJson('/api/paid-leave/grants', [
            'user_id' => $applicant->id,
            'granted_on' => '2026-07-01',
            'expires_on' => '2028-06-30',
            'granted_days' => 10,
            'grant_reason' => '契約テスト',
        ])->assertCreated();
    }

    /** 社員の勤務形態(通常勤務・暦の年度を1つ)。同じ社員の勤務予定はすべてこの勤務形態にそろえる。 */
    private function createContractWorkStyle(User $user): WorkStyle
    {
        $calendar = CompanyCalendar::query()->create(['name' => '2026年度-'.Str::random(6), 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);

        return WorkStyle::query()->create([
            'code' => 'standard-'.Str::random(8), 'name' => '通常勤務', 'work_time_system' => 'fixed',
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
        ]);
    }

    /** 平日の勤務予定(9:00〜18:00・休憩60分)。 */
    private function createContractWorkingDay(User $user, WorkStyle $workStyle, string $date): void
    {
        EmployeeCalendarEntry::query()->create([
            'user_id' => $user->id, 'work_date' => $date, 'work_style_id' => $workStyle->id,
            'day_type' => 'weekday', 'is_working_day' => true, 'is_legal_holiday' => false, 'is_company_holiday' => false,
            'planned_start_at' => "{$date} 09:00:00", 'planned_end_at' => "{$date} 18:00:00",
            'planned_break_minutes' => 60,
        ]);
    }

    /** 会社の休日の勤務予定(休日出勤の対象日)。 */
    private function createContractCompanyHoliday(User $user, WorkStyle $workStyle, string $date): void
    {
        EmployeeCalendarEntry::query()->create([
            'user_id' => $user->id, 'work_date' => $date, 'work_style_id' => $workStyle->id,
            'day_type' => 'company_holiday', 'is_working_day' => false,
            'is_legal_holiday' => false, 'is_company_holiday' => true,
            'planned_break_minutes' => 0,
        ]);
    }

    /**
     * MCP_CALLED_ROUTESの各ルートの要件。feature はEnsureRouteFeatureAccess::featureFor(非公開・プロダクションの可視性は変えない)を
     * リフレクションで呼んだ戻り。permissions・abilities はルートの実効ミドルウェア(グループ由来を含む)の引数。
     * permission は引数の文字列を1要素にする(例: "attendance.read,self")。ability・abilities は引数をカンマで分けた配列。
     *
     * @return array<string, array{feature: ?string, permissions: array<int, string>, abilities: array<int, string>}>
     */
    private function toolRouteRequirements(): array
    {
        $featureFor = new ReflectionMethod(EnsureRouteFeatureAccess::class, 'featureFor');
        $middleware = (new ReflectionClass(EnsureRouteFeatureAccess::class))->newInstanceWithoutConstructor();

        $requirements = [];
        foreach (self::MCP_CALLED_ROUTES as $key) {
            [$method, $template] = explode(' ', $key, 2);
            $route = $this->findRoute($method, 'api'.$template);

            $permissions = [];
            $abilities = [];
            foreach ($route->gatherMiddleware() as $name) {
                if (str_starts_with($name, 'permission:')) {
                    $permissions[] = substr($name, strlen('permission:'));
                } elseif (str_starts_with($name, 'ability:')) {
                    array_push($abilities, ...explode(',', substr($name, strlen('ability:'))));
                } elseif (str_starts_with($name, 'abilities:')) {
                    array_push($abilities, ...explode(',', substr($name, strlen('abilities:'))));
                }
            }

            $requirements[$key] = [
                'feature' => $featureFor->invoke($middleware, substr($template, 1)),
                'permissions' => $permissions,
                'abilities' => $abilities,
            ];
        }

        return $requirements;
    }

    private function findRoute(string $method, string $uri): \Illuminate\Routing\Route
    {
        foreach (Route::getRoutes() as $route) {
            if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                return $route;
            }
        }

        $this->fail("MCPが呼ぶルートが定義されていない: {$method} /{$uri}");
    }
}
