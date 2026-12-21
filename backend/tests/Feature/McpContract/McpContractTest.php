<?php

namespace Tests\Feature\McpContract;

use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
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
    use GrantsApprovalPermission;
    use RefreshDatabase;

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

    /** MCPのget_my_leave_balanceが呼ぶ本人の有給残日数(leave:self:readの限定トークン)。 */
    public function test_paid_leave_balance__limited_token(): void
    {
        [, $applicant] = $this->approverAndApplicant();
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $this->actingAs($hr)->postJson('/api/paid-leave/grants', [
            'user_id' => $applicant->id,
            'granted_on' => '2026-07-01',
            'expires_on' => '2028-06-30',
            'granted_days' => 10,
            'grant_reason' => '契約テスト',
        ])->assertCreated();
        $token = $this->issueToken($applicant, [IntegrationScopeType::LEAVE_SELF_READ]);

        $request = ['method' => 'GET', 'path' => '/paid-leave/balance/mine', 'query' => [], 'body' => []];
        $response = $this->send($token, $request);

        $response->assertOk();
        $this->record('paid_leave_balance__limited_token', $request, $response);
    }
}
