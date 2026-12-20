<?php

namespace Tests\Feature;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\UserManagement\Commands\RecordLocalLogin;
use App\Models\AuthenticationKeyType;
use App\Models\Device;
use App\Models\DeviceOwnerType;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * UC-M003: 監査ログの操作経路(入力元)。一覧の列・CSVの列・operation_routeの絞り込みを、
 * 実際のHTTP操作で記録されたイベントに対して確かめる(stored_eventsのmeta_dataを経由する)。
 */
class AuditLogOperationRouteTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTES = ['web', 'integration', 'device', 'system'];

    private const CSV_HEADER = 'occurred_at,aggregate_type,aggregate_id,event_type,operation_route,integration_client_type,payload';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->assignRole($this->admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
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
     * 管理者として監査ログAPIを呼ぶ。
     */
    private function auditLog(string $path, array $query = [])
    {
        $this->app['auth']->forgetGuards();
        $url = $path.($query === [] ? '' : '?'.http_build_query($query));

        return $this->flushHeaders()->actingAs($this->admin)->getJson($url);
    }

    /**
     * 従業員の連携トークン(MCPクライアント)を発行する。
     */
    private function createIntegrationToken(User $employee): string
    {
        $created = $this->actingAs($employee)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::MCP_CLIENT,
            'client_name' => 'Claude連携',
            'purpose' => '打刻',
            'scopes' => [IntegrationScopeType::ATTENDANCE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK],
        ])->assertCreated();

        return $created->json('token');
    }

    /**
     * 端末(共有端末)のトークンと、打刻に使うNFCカードを用意する。
     */
    private function createDeviceToken(User $employee): array
    {
        $this->actingAs($employee)->postJson('/api/users/me/authentication-keys', [
            'key_type' => AuthenticationKeyType::NFC_UID,
            'display_name' => 'カード',
            'raw_key_value' => 'NFC-UID-OPROUTE',
        ])->assertCreated();

        $device = Device::factory()->create([
            'owner_type' => DeviceOwnerType::ORGANIZATION_SHARED,
            'default_work_location_type' => 'office',
        ]);

        return [$device, $device->createToken('device', ['recorder:punch'])->plainTextToken];
    }

    /**
     * 4経路(Web・連携・端末・システム)の操作をそれぞれ1回ずつ行う。
     * 同日の出勤打刻は1回しか通らないため、経路ごとに別の従業員で打刻する。
     */
    private function performOneOperationPerRoute(): void
    {
        // web: セッション(SPA)での打刻
        $web = User::factory()->create();
        $this->actingAs($web)->postJson('/api/attendance/clock-in')->assertSuccessful();

        // integration: MCPクライアントの連携トークンでの打刻
        $integration = User::factory()->create();
        $integrationToken = $this->createIntegrationToken($integration);
        $this->asToken($integrationToken)->postJson('/api/attendance/clock-in')->assertSuccessful();

        // device: 端末(NFCカード)での打刻
        $device = User::factory()->create();
        [, $deviceToken] = $this->createDeviceToken($device);
        $this->asToken($deviceToken)->postJson('/api/device-punches', [
            'work_date' => '2026-07-18',
            'punch_type' => 'clock_in',
            'punched_at' => '2026-07-18T09:00:00+09:00',
            'authentication_key_value' => 'NFC-UID-OPROUTE',
        ])->assertSuccessful();

        // system: HTTPの外からのCommand(CLI・ジョブと同じ経路)
        app(CommandBus::class)->dispatch(new RecordLocalLogin(userId: $web->id));
    }

    public function test_each_route_is_listed_with_its_operation_route_and_integration_client_type(): void
    {
        $this->performOneOperationPerRoute();

        foreach (self::ROUTES as $route) {
            $rows = $this->auditLog('/api/admin/audit-log', ['operation_route' => $route])->assertOk()->json('data');

            $this->assertNotEmpty($rows, "{$route} の経路のイベントが一覧に出ていない");
            foreach ($rows as $row) {
                $this->assertSame($route, $row['operation_route']);
            }
        }

        $all = $this->auditLog('/api/admin/audit-log')->assertOk()->json('data');
        $integrationRows = array_values(array_filter($all, fn ($row) => $row['operation_route'] === 'integration'));
        $this->assertNotEmpty($integrationRows);
        foreach ($integrationRows as $row) {
            $this->assertSame('mcp_client', $row['integration_client_type']);
        }

        foreach ($all as $row) {
            if ($row['operation_route'] !== 'integration') {
                $this->assertNull($row['integration_client_type'], "{$row['operation_route']} の経路に連携種別が付いている");
            }
        }
    }

    public function test_device_and_system_rows_have_the_expected_routes_in_the_list(): void
    {
        $this->performOneOperationPerRoute();

        $device = $this->auditLog('/api/admin/audit-log', ['operation_route' => 'device'])->assertOk()->json('data');
        $this->assertNotEmpty($device);
        foreach ($device as $row) {
            $this->assertNull($row['integration_client_type']);
        }

        $system = $this->auditLog('/api/admin/audit-log', ['operation_route' => 'system'])->assertOk()->json('data');
        $this->assertNotEmpty($system);
        $this->assertContains('user.logged_in', array_column($system, 'event_type'));
    }

    public function test_events_without_meta_are_listed_as_null_and_match_no_route_filter(): void
    {
        $this->performOneOperationPerRoute();

        // メタの無い過去イベント(meta_dataにoperation_routeが無い)と、経路だけ持つが連携種別の無いイベントを直接入れる。
        $legacyId = $this->insertStoredEventWithMeta('{}');
        $integrationWithoutClientTypeId = $this->insertStoredEventWithMeta('{"operation_route":"integration","integration_id":"00000000-0000-0000-0000-000000000001"}');

        $all = collect($this->auditLog('/api/admin/audit-log')->assertOk()->json('data'));
        $legacy = $all->firstWhere('id', $legacyId);
        $this->assertNotNull($legacy, 'メタの無いイベントが一覧に出ていない');
        $this->assertNull($legacy['operation_route']);
        $this->assertNull($legacy['integration_client_type']);

        $withoutClientType = $all->firstWhere('id', $integrationWithoutClientTypeId);
        $this->assertSame('integration', $withoutClientType['operation_route']);
        $this->assertNull($withoutClientType['integration_client_type']);

        foreach (self::ROUTES as $route) {
            $rows = collect($this->auditLog('/api/admin/audit-log', ['operation_route' => $route])->assertOk()->json('data'));
            $this->assertNotEmpty($rows);
            $this->assertNull($rows->firstWhere('id', $legacyId), "メタの無いイベントが {$route} の絞り込みに出た");
        }
    }

    public function test_operation_route_filter_narrows_to_that_route_only(): void
    {
        $this->performOneOperationPerRoute();

        $unfiltered = count($this->auditLog('/api/admin/audit-log')->assertOk()->json('data'));

        $total = 0;
        foreach (self::ROUTES as $route) {
            $rows = $this->auditLog('/api/admin/audit-log', ['operation_route' => $route])->assertOk()->json('data');
            $total += count($rows);
        }

        // 4経路の絞り込みは互いに重ならず、合計は絞り込み無しの件数と一致する(メタ無しのイベントは含まれない)。
        $this->assertSame($unfiltered, $total);
    }

    public function test_empty_operation_route_filter_means_no_filter(): void
    {
        $this->performOneOperationPerRoute();

        $unfiltered = $this->auditLog('/api/admin/audit-log')->assertOk()->json('data');
        $empty = $this->auditLog('/api/admin/audit-log', ['operation_route' => ''])->assertOk()->json('data');

        $this->assertSame($unfiltered, $empty);
    }

    public function test_operation_route_filter_rejects_values_outside_the_four_routes_with_422(): void
    {
        // 前後の空白はLaravelのTrimStringsで除かれるため対象外(除いた後の値で判定される)。
        $invalid = ['unknown', 'WEB', 'mcp', 'api', '%', 'web%', '_eb', 'null'];

        foreach ($invalid as $value) {
            $this->auditLog('/api/admin/audit-log', ['operation_route' => $value])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('operation_route');
        }

        $this->auditLog('/api/admin/audit-log', ['operation_route' => ['web']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('operation_route');
    }

    public function test_csv_export_has_operation_route_and_integration_client_type_before_payload(): void
    {
        $this->performOneOperationPerRoute();

        $response = $this->auditLog('/api/admin/audit-log/export');
        $response->assertOk();

        $lines = array_values(array_filter(explode("\n", trim($response->streamedContent())), fn ($line) => $line !== ''));
        $this->assertSame(self::CSV_HEADER, $lines[0]);

        $rows = array_map(fn (string $line) => str_getcsv($line), array_slice($lines, 1));
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertCount(7, $row, 'CSVの列数が7(payloadは最後)になっていない');
            $this->assertContains($row[4], array_merge(self::ROUTES, ['']));
            if ($row[4] === 'integration') {
                $this->assertSame('mcp_client', $row[5]);
            } else {
                $this->assertSame('', $row[5]);
            }
            $this->assertJson($row[6]);
        }
    }

    public function test_csv_export_respects_the_operation_route_filter_and_rejects_invalid_values(): void
    {
        $this->performOneOperationPerRoute();

        $response = $this->auditLog('/api/admin/audit-log/export', ['operation_route' => 'integration']);
        $response->assertOk();

        $rows = array_map(fn (string $line) => str_getcsv($line), array_slice(array_values(array_filter(explode("\n", trim($response->streamedContent())))), 1));
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame('integration', $row[4]);
        }

        $this->auditLog('/api/admin/audit-log/export', ['operation_route' => 'unknown'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('operation_route');
    }

    public function test_non_admin_cannot_use_the_audit_log_index_or_csv_export(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->getJson('/api/admin/audit-log?operation_route=web')->assertForbidden();
        $this->actingAs($employee)->getJson('/api/admin/audit-log/export?operation_route=web')->assertForbidden();
    }

    /**
     * meta_dataを直接指定してstored_eventsへ1件入れる(メタの無い過去イベントの再現)。
     */
    private function insertStoredEventWithMeta(string $metaJson): int
    {
        return (int) DB::table('stored_events')->insertGetId([
            'aggregate_uuid' => '00000000-0000-0000-0000-0000000000aa',
            'aggregate_version' => random_int(1, 1000000),
            'event_version' => 1,
            'event_class' => 'workflow_request.drafted',
            'event_properties' => json_encode(['title' => '過去イベント']),
            'meta_data' => $metaJson,
            'created_at' => now(),
        ]);
    }
}
