<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendancePunch;
use App\Models\AuthenticationKeyType;
use App\Models\Device;
use App\Models\DeviceOwnerType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 打刻の「時刻指定」の区別(is_time_specified)の入口ごとの値(変更セット 20261224-punch-time-specified 決定2・4)、
 * 未来時刻は拒否しない(決定7)、訂正の時刻指定(決定4・10は PunchInputSourceTest)、限定トークンの訂正・削除(決定9)。
 * 基準時刻は2026-07-09 12:00(JST)に固定する。
 */
class PunchTimeSpecifiedTest extends TestCase
{
    use RefreshDatabase;

    private const WORK_DATE = '2026-07-09';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::WORK_DATE.'T12:00:00+09:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function punchOf(User $employee, string $status = 'active'): AttendancePunch
    {
        return AttendancePunch::query()
            ->where('user_id', $employee->id)
            ->where('status', $status)
            ->orderByDesc('punched_at')
            ->firstOrFail();
    }

    /** @return list<array<string, mixed>> */
    private function eventProperties(string $eventClass): array
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->orderBy('id')->get()
            ->map(fn ($row) => json_decode((string) $row->event_properties, true))
            ->all();
    }

    public function test_a_web_clock_in_button_is_recorded_as_not_time_specified(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();

        $this->assertFalse($this->punchOf($employee)->is_time_specified);
        $this->assertSame(false, Arr::get($this->eventProperties('attendance_punch.recorded')[0], 'isTimeSpecified'));
    }

    public function test_a_punch_added_with_a_time_is_recorded_as_time_specified_and_the_declared_value_is_ignored(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
            // 申告値は受けない(サーバーが入口で決める)。
            'is_time_specified' => false,
            'source' => 'device:nfc_reader',
        ])->assertSuccessful()
            ->assertJsonPath('is_time_specified', true);

        $this->assertTrue($this->punchOf($employee)->is_time_specified);
        $this->assertSame(true, Arr::get($this->eventProperties('attendance_punch.recorded')[0], 'isTimeSpecified'));
    }

    public function test_a_device_punch_is_recorded_as_not_time_specified(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/users/me/authentication-keys', [
            'key_type' => AuthenticationKeyType::NFC_UID,
            'display_name' => 'カード',
            'raw_key_value' => 'NFC-TIME-001',
        ])->assertCreated();

        $device = Device::factory()->create(['owner_type' => DeviceOwnerType::ORGANIZATION_SHARED]);
        $token = $device->createToken('device', ['recorder:punch'])->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken($token)->postJson('/api/device-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
            'authentication_key_value' => 'NFC-TIME-001',
        ])->assertSuccessful();

        $this->assertFalse($this->punchOf($employee)->is_time_specified);
    }

    public function test_a_correction_is_recorded_as_time_specified_in_the_new_row_and_the_event(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $original = $this->punchOf($employee);

        $this->actingAs($employee)->putJson("/api/attendance-punches/{$original->id}", [
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T08:50:00+09:00',
            'reason' => '時刻の誤り',
        ])->assertSuccessful()->assertJsonPath('is_time_specified', true);

        $this->assertTrue($this->punchOf($employee)->is_time_specified);
        // 元の行は訂正前の値(押した時刻=false)のまま残る。
        $this->assertFalse((bool) $this->punchOf($employee, 'corrected')->is_time_specified);
        $this->assertSame(true, Arr::get($this->eventProperties('attendance_punch.corrected')[0], 'isTimeSpecified'));
    }

    public function test_a_punch_with_a_future_time_is_recorded_as_time_specified(): void
    {
        // 未来時刻は拒否しない(変更セット 20261224-punch-time-specified 決定7・利用者の指示 2026-12-24)。
        // 手動の記録か正しい記録かが分かれば足りる。
        $employee = User::factory()->create();
        $future = Carbon::now()->addDay()->setTime(9, 0, 0)->format('Y-m-d\TH:i:sP');

        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => Carbon::parse($future)->toDateString(),
            'punch_type' => 'clock_in',
            'punched_at' => $future,
        ])->assertSuccessful()->assertJsonPath('is_time_specified', true);

        $this->assertTrue((bool) $this->punchOf($employee)->is_time_specified);
        $this->assertSame(1, AttendancePunch::query()->where('user_id', $employee->id)->count());
    }

    public function test_a_correction_and_a_deletion_without_a_reason_succeed(): void
    {
        // 訂正・削除の reason は任意(利用者の指示 2026-12-24)。省略した場合は null で記録し、作り直しても一致する。
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
        ])->assertSuccessful();
        $original = $this->punchOf($employee);

        $this->actingAs($employee)->putJson("/api/attendance-punches/{$original->id}", [
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T08:50:00+09:00',
        ])->assertSuccessful();
        $this->assertNull(Arr::get($this->eventProperties('attendance_punch.corrected')[0], 'reason'));
        $corrected = $this->punchOf($employee);

        $this->actingAs($employee)->deleteJson("/api/attendance-punches/{$corrected->id}")->assertSuccessful();
        $this->assertNull(Arr::get($this->eventProperties('attendance_punch.deleted')[0], 'reason'));
        $this->assertSame('deleted', $this->punchOf($employee, 'deleted')->status);
    }

    public function test_a_limited_token_with_punch_correct_can_correct_and_delete_its_own_punch(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE, 'punch_type' => 'clock_in', 'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
        ])->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE, 'punch_type' => 'clock_out', 'punched_at' => self::WORK_DATE.'T11:00:00+09:00',
        ])->assertSuccessful();

        $token = $employee->createToken('punch-correct', ['attendance:self:punch_correct'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $clockIn = AttendancePunch::query()->where('user_id', $employee->id)->where('punch_type', 'clock_in')->firstOrFail();
        $this->flushHeaders()->withToken($token)->putJson("/api/attendance-punches/{$clockIn->id}", [
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T08:55:00+09:00',
            'reason' => '時刻の誤り',
        ])->assertSuccessful();

        $clockOut = AttendancePunch::query()->where('user_id', $employee->id)->where('punch_type', 'clock_out')->firstOrFail();
        $this->flushHeaders()->withToken($token)->deleteJson("/api/attendance-punches/{$clockOut->id}", [
            'reason' => '重複',
        ])->assertSuccessful();
    }

    public function test_the_break_and_clock_out_buttons_are_recorded_as_not_time_specified(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        Carbon::setTestNow(Carbon::parse(self::WORK_DATE.'T12:10:00+09:00'));
        $this->actingAs($employee)->postJson('/api/attendance/break/start')->assertSuccessful();
        Carbon::setTestNow(Carbon::parse(self::WORK_DATE.'T12:20:00+09:00'));
        $this->actingAs($employee)->postJson('/api/attendance/break/end')->assertSuccessful();
        Carbon::setTestNow(Carbon::parse(self::WORK_DATE.'T12:30:00+09:00'));
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();

        $punches = AttendancePunch::query()->where('user_id', $employee->id)->get();
        $this->assertCount(4, $punches);
        $this->assertSame([false, false, false, false], $punches->pluck('is_time_specified')->all());
        $recorded = $this->eventProperties('attendance_punch.recorded');
        $this->assertCount(4, $recorded);
        $this->assertSame([false, false, false, false], array_map(fn (array $p) => Arr::get($p, 'isTimeSpecified'), $recorded));
    }

    public function test_an_offline_resend_of_a_device_punch_is_recorded_as_not_time_specified(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/users/me/authentication-keys', [
            'key_type' => AuthenticationKeyType::NFC_UID,
            'display_name' => 'カード',
            'raw_key_value' => 'NFC-TIME-002',
        ])->assertCreated();

        $device = Device::factory()->create(['owner_type' => DeviceOwnerType::ORGANIZATION_SHARED]);
        $token = $device->createToken('device', ['recorder:punch'])->plainTextToken;
        $payload = [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
            'authentication_key_value' => 'NFC-TIME-002',
            'is_offline' => true,
            'idempotency_key' => 'offline-resend-time-001',
        ];

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken($token)->postJson('/api/device-punches', $payload)->assertSuccessful();
        // オフラインキューからの再送(同じ冪等性キー)。
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken($token)->postJson('/api/device-punches', $payload)->assertSuccessful();

        $punch = $this->punchOf($employee);
        $this->assertTrue((bool) $punch->is_offline);
        $this->assertFalse($punch->is_time_specified);
        $this->assertSame(1, AttendancePunch::query()->count());
        $this->assertSame(false, Arr::get($this->eventProperties('attendance_punch.recorded')[0], 'isTimeSpecified'));
    }

    public function test_a_limited_token_without_punch_correct_cannot_correct_or_delete_punches(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE, 'punch_type' => 'clock_in', 'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
        ])->assertSuccessful();
        $punch = $this->punchOf($employee);

        $token = $employee->createToken('other', ['attendance:self:read', 'attendance:self:clock'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->flushHeaders()->withToken($token)->putJson("/api/attendance-punches/{$punch->id}", [
            'punch_type' => 'clock_in', 'punched_at' => self::WORK_DATE.'T08:55:00+09:00', 'reason' => '誤り',
        ])->assertStatus(403);
        $this->flushHeaders()->withToken($token)->deleteJson("/api/attendance-punches/{$punch->id}", [
            'reason' => '誤り',
        ])->assertStatus(403);
        $this->assertSame('active', $this->punchOf($employee)->status);
    }
}
