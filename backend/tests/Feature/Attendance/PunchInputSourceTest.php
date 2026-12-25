<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendancePunch;
use App\Models\AuthenticationKeyType;
use App\Models\Device;
use App\Models\DeviceOwnerType;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\PunchStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 打刻の入力元(attendance_punches.source・integration_id)が認証情報から決まり、申告値で偽装できないこと。
 * 訂正は元の打刻の入力元を引き継ぐこと。イベントに integrationId が残ること。
 * (PunchInputSource・RecordAttendancePunchHandler・訂正Handler・Projectorの結合)
 */
class PunchInputSourceTest extends TestCase
{
    use RefreshDatabase;

    private const WORK_DATE = '2026-07-09';

    /**
     * 認証情報を差し替えてトークンで呼ぶ(actingAsで設定済みのユーザーを解除する)。
     */
    private function asToken(string $plainTextToken): self
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withToken($plainTextToken);
    }

    /**
     * 連携を作り、その連携トークンを返す。
     *
     * @param  array<int, string>  $scopes
     * @return array{integration_id: string, token: string}
     */
    private function createIntegration(User $employee, string $clientType, array $scopes = [IntegrationScopeType::ATTENDANCE_SELF_CLOCK]): array
    {
        $this->actingAs($employee); // テストの基礎権限(従業員ロール)を付与する
        $created = $this->actingAs($employee)->postJson('/api/users/me/integrations', [
            'client_type' => $clientType,
            'client_name' => '打刻連携',
            'purpose' => '打刻',
            'scopes' => $scopes,
        ])->assertCreated();

        return ['integration_id' => (string) $created->json('integration.id'), 'token' => (string) $created->json('token')];
    }

    private function punchOf(User $employee, string $status = PunchStatus::ACTIVE): AttendancePunch
    {
        return AttendancePunch::query()
            ->where('user_id', $employee->id)
            ->where('status', $status)
            ->orderByDesc('punched_at')
            ->firstOrFail();
    }

    /**
     * @return list<array<string, mixed>> 指定イベント種別の event_properties(JSONを復元)
     */
    private function eventProperties(string $eventClass): array
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->orderBy('id')->get()
            ->map(fn ($row) => json_decode((string) $row->event_properties, true))
            ->all();
    }

    public function test_a_web_token_cannot_declare_its_source(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee);
        $token = $employee->createToken('api')->plainTextToken;

        $this->asToken($token)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => '2026-07-09T09:00:00+09:00',
            'source' => 'device:nfc_reader',
        ])->assertSuccessful();

        $punch = $this->punchOf($employee);
        $this->assertSame('web', $punch->source);
        $this->assertNull($punch->integration_id);
    }

    public function test_an_integration_token_cannot_declare_web_as_its_source(): void
    {
        $employee = User::factory()->create();
        $integration = $this->createIntegration($employee, IntegrationClientType::API_CLIENT);

        $this->asToken($integration['token'])->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => '2026-07-09T09:00:00+09:00',
            'source' => 'web',
        ])->assertSuccessful();

        $punch = $this->punchOf($employee);
        $this->assertSame('integration:api_client', $punch->source);
        $this->assertSame($integration['integration_id'], $punch->integration_id);
    }

    public function test_an_mcp_clock_in_is_recorded_as_integration_mcp_client_with_the_integration_id(): void
    {
        $employee = User::factory()->create();
        $integration = $this->createIntegration($employee, IntegrationClientType::MCP_CLIENT);

        $this->asToken($integration['token'])->postJson('/api/attendance/clock-in')->assertSuccessful();

        $punch = $this->punchOf($employee);
        $this->assertSame('integration:mcp_client', $punch->source);
        $this->assertSame($integration['integration_id'], $punch->integration_id);
    }

    public function test_a_limited_token_without_a_client_type_is_recorded_as_integration_without_client_type(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee); // テストの基礎権限(従業員ロール)を付与する
        $token = $employee->createToken('orphan', [IntegrationScopeType::ATTENDANCE_SELF_CLOCK])->plainTextToken;

        $this->asToken($token)->postJson('/api/attendance/clock-in')->assertSuccessful();

        $punch = $this->punchOf($employee);
        $this->assertSame('integration', $punch->source);
        $this->assertNull($punch->integration_id);
    }

    public function test_a_device_punch_is_recorded_with_the_device_type_and_no_integration(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/users/me/authentication-keys', [
            'key_type' => AuthenticationKeyType::NFC_UID,
            'display_name' => 'カード',
            'raw_key_value' => 'NFC-SOURCE-001',
        ])->assertCreated();

        $device = Device::factory()->create(['owner_type' => DeviceOwnerType::ORGANIZATION_SHARED]);
        $token = $device->createToken('device', ['recorder:punch'])->plainTextToken;

        $this->asToken($token)->postJson('/api/device-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => '2026-07-09T09:00:00+09:00',
            'authentication_key_value' => 'NFC-SOURCE-001',
        ])->assertSuccessful();

        $punch = $this->punchOf($employee);
        $this->assertSame('device:'.$device->device_type, $punch->source);
        $this->assertSame((string) $device->id, (string) $punch->device_id);
        $this->assertNull($punch->integration_id);
    }

    public function test_a_correction_takes_the_source_and_integration_id_of_the_correcting_operation(): void
    {
        $employee = User::factory()->create();
        $integration = $this->createIntegration($employee, IntegrationClientType::MCP_CLIENT);
        $this->asToken($integration['token'])->postJson('/api/attendance/clock-in')->assertSuccessful();
        $original = $this->punchOf($employee);

        // 訂正は社員本人のWeb画面(セッション)から行う。訂正後の行の入力元は訂正した操作(web)のものになり、元の打刻(連携)のものは引き継がない(変更セット 20261224-punch-time-specified 決定10)。
        $this->actingAs($employee)->putJson("/api/attendance-punches/{$original->id}", [
            'punch_type' => 'clock_in',
            'punched_at' => '2026-07-09T08:30:00+09:00',
            'reason' => '時刻の誤り',
        ])->assertSuccessful();

        $corrected = $this->punchOf($employee);
        $this->assertNotSame($original->id, $corrected->id);
        $this->assertSame('web', $corrected->source);
        $this->assertNull($corrected->integration_id);
        $this->assertTrue((bool) $corrected->is_time_specified);
        $this->assertSame('corrected', $this->punchOf($employee, PunchStatus::CORRECTED)->status);
    }

    public function test_recorded_and_corrected_events_carry_the_integration_id_and_web_punches_carry_null(): void
    {
        $employee = User::factory()->create();
        $integration = $this->createIntegration($employee, IntegrationClientType::MCP_CLIENT);
        $this->asToken($integration['token'])->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_out',
            'punched_at' => '2026-07-09T18:00:00+09:00',
        ])->assertSuccessful();
        $this->actingAs($employee)->putJson("/api/attendance-punches/{$this->punchOf($employee)->id}", [
            'punch_type' => 'clock_out',
            'punched_at' => '2026-07-09T18:30:00+09:00',
            'reason' => '時刻の誤り',
        ])->assertSuccessful();

        $recorded = $this->eventProperties('attendance_punch.recorded');
        $this->assertSame([$integration['integration_id'], null], array_column($recorded, 'integrationId'));
        $this->assertSame(['integration:mcp_client', 'web'], array_column($recorded, 'source'));

        $corrected = $this->eventProperties('attendance_punch.corrected');
        $this->assertCount(1, $corrected);
        $this->assertNull(Arr::get($corrected[0], 'integrationId'));
        $this->assertSame('web', Arr::get($corrected[0], 'source'));
        $this->assertTrue(Arr::get($corrected[0], 'isTimeSpecified'));
    }
}
