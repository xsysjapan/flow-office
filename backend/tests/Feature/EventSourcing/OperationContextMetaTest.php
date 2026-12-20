<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\UserManagement\Commands\RecordLocalLogin;
use App\Models\ApplicationIntegration;
use App\Models\AuthenticationKey;
use App\Models\AuthenticationKeyType;
use App\Models\Device;
use App\Models\DeviceOwnerType;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\McpLinkCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\Support\RecordLocalLoginQueuedJob;
use Tests\TestCase;

/**
 * stored_eventsのmeta_dataに操作経路(入力元)が残ることを、経路ごとにHTTPから確かめる。
 * (OperationContext・ミドルウェア・OperationContextStoredEventRepositoryの結合)
 */
class OperationContextMetaTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    private const CONTEXT_KEYS = ['operation_route', 'integration_id', 'integration_client_type', 'device_id'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
    }

    private function lastEventId(): int
    {
        return (int) (DB::table('stored_events')->max('id') ?? 0);
    }

    /**
     * @return list<array<string, mixed>> 指定IDより後に保存されたイベントの文脈キー(meta_dataから抜粋)
     */
    private function contextsSince(int $lastId): array
    {
        // JSON列のキー順はDBで異なる(MySQLは正規化する)ため、キー順に依存しないようksortで揃える。
        return DB::table('stored_events')->where('id', '>', $lastId)->orderBy('id')->get()
            ->map(fn ($row) => $this->sortedKeys(Arr::only(json_decode((string) $row->meta_data, true), self::CONTEXT_KEYS)))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function sortedKeys(array $values): array
    {
        ksort($values);

        return $values;
    }

    /**
     * 指定IDより後のイベントが1件以上あり、すべて期待する文脈であることを確かめる。
     *
     * @param  array<string, mixed>  $expected
     */
    private function assertAllEventsHaveContext(int $lastId, array $expected): void
    {
        $contexts = $this->contextsSince($lastId);

        $this->assertNotEmpty($contexts, '文脈を確かめるイベントが保存されていない');
        foreach ($contexts as $context) {
            $this->assertSame($this->sortedKeys($expected), $context);
        }
    }

    /**
     * 認証情報を差し替えてトークンで呼ぶ(actingAsで設定済みのユーザーを解除する)。
     */
    private function asToken(string $plainTextToken): self
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withToken($plainTextToken);
    }

    /**
     * @param  array<int, string>  $scopes
     * @return array{code: string, nonce: string, integration_id: string}
     */
    private function authorizeAs(User $user, array $scopes, array $claims = []): array
    {
        $nonce = $claims['nonce'] ?? $this->mcpNonce();
        $response = $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest($claims),
            'scopes' => $scopes,
        ])->assertCreated();

        return [
            'code' => $this->codeFromRedirect($response->json('data.redirect_url')),
            'nonce' => $nonce,
            'integration_id' => McpLinkCode::query()->where('nonce', $nonce)->firstOrFail()->integration_id,
        ];
    }

    private function exchange(string $code, string $nonce, ?string $replace = null)
    {
        return $this->postJson('/api/integrations/mcp-link/exchange', [
            'code' => $code, 'nonce' => $nonce, 'replace_integration_id' => $replace,
        ], ['X-Mcp-Link-Secret' => self::MCP_SHARED_SECRET]);
    }

    public function test_session_request_is_recorded_as_web(): void
    {
        $employee = User::factory()->create();
        $before = $this->lastEventId();

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();

        $this->assertAllEventsHaveContext($before, ['operation_route' => 'web']);
    }

    public function test_spa_token_with_wildcard_ability_is_recorded_as_web(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee); // テストの基礎権限(従業員ロール)を付与する
        $token = $employee->createToken('api')->plainTextToken;
        $before = $this->lastEventId();

        $this->asToken($token)->postJson('/api/attendance/clock-in')->assertSuccessful();

        $this->assertAllEventsHaveContext($before, ['operation_route' => 'web']);
    }

    public function test_registered_integration_token_is_recorded_with_its_id_and_client_type_and_chain_inherits_it(): void
    {
        $employee = User::factory()->create();
        $created = $this->actingAs($employee)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::MCP_CLIENT,
            'client_name' => 'Claude連携',
            'purpose' => '打刻',
            'scopes' => [IntegrationScopeType::ATTENDANCE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK],
        ])->assertCreated();
        $integrationId = $created->json('integration.id');
        $before = $this->lastEventId();

        // 打刻は連鎖(同期Reactor)で複数のイベントになる。連鎖の後続も起点の文脈を持つことを確かめる。
        $this->asToken($created->json('token'))->postJson('/api/attendance/clock-in')->assertSuccessful();

        $expected = [
            'operation_route' => 'integration',
            'integration_id' => $integrationId,
            'integration_client_type' => 'mcp_client',
        ];
        $this->assertAllEventsHaveContext($before, $expected);
        $this->assertGreaterThanOrEqual(2, count($this->contextsSince($before)), '同期Reactorの連鎖が起きていない');
    }

    public function test_limited_token_without_an_integration_row_is_integration_without_id(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee); // テストの基礎権限(従業員ロール)を付与する
        $token = $employee->createToken('orphan', [IntegrationScopeType::ATTENDANCE_SELF_CLOCK])->plainTextToken;
        $before = $this->lastEventId();

        $this->asToken($token)->postJson('/api/attendance/clock-in')->assertSuccessful();

        // 引けない限定トークンはwebにフォールバックしない。
        $this->assertAllEventsHaveContext($before, ['operation_route' => 'integration']);
    }

    public function test_device_punch_is_recorded_with_the_device_id(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/users/me/authentication-keys', [
            'key_type' => AuthenticationKeyType::NFC_UID,
            'display_name' => 'カード',
            'raw_key_value' => 'NFC-UID-001',
        ])->assertCreated();

        $device = Device::factory()->create([
            'owner_type' => DeviceOwnerType::ORGANIZATION_SHARED,
            'default_work_location_type' => 'office',
        ]);
        $token = $device->createToken('device', ['recorder:punch'])->plainTextToken;
        $before = $this->lastEventId();

        $this->asToken($token)->postJson('/api/device-punches', [
            'work_date' => '2026-07-18',
            'punch_type' => 'clock_in',
            'punched_at' => '2026-07-18T09:00:00+09:00',
            'authentication_key_value' => 'NFC-UID-001',
        ])->assertSuccessful();

        $this->assertAllEventsHaveContext($before, ['operation_route' => 'device', 'device_id' => (string) $device->id]);
    }

    public function test_onboarding_and_local_login_before_authentication_are_recorded_as_web(): void
    {
        $this->seed([\Database\Seeders\UserManagementSeeder::class, \Database\Seeders\AccessControlSeeder::class]);

        $before = $this->lastEventId();
        $this->postJson('/api/onboarding/local', [
            'admin_name' => 'テスト管理者',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'correct-horse-battery-staple',
        ])->assertOk();
        $this->assertAllEventsHaveContext($before, ['operation_route' => 'web']);

        $before = $this->lastEventId();
        $this->postJson('/api/auth/local-login', [
            'email' => 'admin@example.com',
            'password' => 'correct-horse-battery-staple',
        ])->assertOk();
        $this->assertAllEventsHaveContext($before, ['operation_route' => 'web']);
    }

    public function test_mcp_link_exchange_before_authentication_is_recorded_as_web(): void
    {
        $user = User::factory()->create();
        $old = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('1')]);
        $this->exchange($old['code'], $old['nonce'])->assertOk();
        $new = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('2')]);

        // 交換は認証前の経路。置換で旧連携を失効させる(RevokeIntegration)のイベントが文脈web。
        $before = $this->lastEventId();
        $this->exchange($new['code'], $new['nonce'], $old['integration_id'])->assertOk();

        $this->assertAllEventsHaveContext($before, ['operation_route' => 'web']);
        $this->assertSame(1, DB::table('stored_events')->where('id', '>', $before)->where('event_class', 'application_integration.revoked')->count());
    }

    public function test_an_operation_dispatched_directly_after_a_request_is_recorded_as_system(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();

        // HTTPが終わった後の直接dispatchは、前のリクエストの文脈を引き継がない。
        $before = $this->lastEventId();
        app(CommandBus::class)->dispatch(new RecordLocalLogin(userId: $employee->id));

        $this->assertAllEventsHaveContext($before, ['operation_route' => 'system']);
    }

    public function test_queued_job_is_recorded_as_system_even_when_queued_during_a_web_request(): void
    {
        $employee = User::factory()->create();
        config(['queue.default' => 'database']);

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();

        // ジョブはHTTPの外(ワーカー)で実行される。DBキューに積み、queue:workで実行する。
        dispatch(new RecordLocalLoginQueuedJob($employee->id));
        $this->assertSame(1, DB::table('jobs')->count());

        $before = $this->lastEventId();
        $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();

        $this->assertAllEventsHaveContext($before, ['operation_route' => 'system']);
    }
}
