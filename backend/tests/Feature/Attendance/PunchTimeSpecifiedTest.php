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
 * 未来時刻の拒否(決定7)、訂正の時刻指定(決定4・10は PunchInputSourceTest)、限定トークンの訂正・削除(決定9)。
 * 基準時刻は2026-07-09 12:00(JST)に固定し、未来時刻の判定を決まった値で確かめる。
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

    public function test_a_punch_five_minutes_ahead_is_accepted_and_six_minutes_ahead_is_rejected(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T12:05:00+09:00',
        ])->assertSuccessful();

        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_out',
            'punched_at' => self::WORK_DATE.'T12:06:00+09:00',
        ])->assertStatus(422)->assertJsonPath('message', '未来の時刻は指定できません。');

        $this->assertSame(1, AttendancePunch::query()->where('user_id', $employee->id)->count());
    }

    public function test_the_future_check_compares_absolute_instants_across_offsets(): void
    {
        // 基準 12:00+09:00 = 03:00Z。UTCで表した +5分(03:05Z)は可、+6分(03:06Z)は不可。
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => '2026-07-09T03:05:00Z',
        ])->assertSuccessful();

        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_out',
            'punched_at' => '2026-07-09T03:06:00Z',
        ])->assertStatus(422);
    }

    public function test_a_correction_to_a_future_time_is_rejected_and_nothing_changes(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
        ])->assertSuccessful();
        $original = $this->punchOf($employee);

        $this->actingAs($employee)->putJson("/api/attendance-punches/{$original->id}", [
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T12:06:00+09:00',
            'reason' => '誤り',
        ])->assertStatus(422)->assertJsonPath('message', '未来の時刻は指定できません。');

        $this->assertSame('active', $this->punchOf($employee)->status);
        $this->assertSame(1, AttendancePunch::query()->where('user_id', $employee->id)->count());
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
