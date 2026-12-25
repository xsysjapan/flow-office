<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendancePunch;
use App\Models\PunchStatus;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 打刻の訂正で作られる新しい行の actor_user_id は、訂正を行った利用者(actor)になる(RecordAttendancePunchの追加と同じ流儀)。
 * 過去に作られた訂正行は書き換えない(新しい訂正から適用する)。
 */
class PunchCorrectionActorTest extends TestCase
{
    use RefreshDatabase;

    private const WORK_DATE = '2026-07-09';

    private function punchOf(User $user, string $status = PunchStatus::ACTIVE): AttendancePunch
    {
        return AttendancePunch::query()->where('user_id', $user->id)->where('status', $status)->firstOrFail();
    }

    public function test_a_self_correction_records_the_employee_as_the_actor_of_the_new_row(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
            'source' => 'web',
        ])->assertSuccessful();
        $original = $this->punchOf($employee);

        $this->actingAs($employee)->putJson("/api/attendance-punches/{$original->id}", [
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T08:45:00+09:00',
            'reason' => '時刻の誤り',
        ])->assertSuccessful();

        $corrected = $this->punchOf($employee);
        $this->assertNotSame($original->id, $corrected->id);
        $this->assertSame($employee->id, $corrected->actor_user_id);
    }

    public function test_an_admin_correction_records_the_admin_as_the_actor_not_the_punch_owner(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
            'source' => 'web',
        ])->assertSuccessful();
        $original = $this->punchOf($employee);

        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));

        $this->actingAs($admin)->putJson("/api/attendance-punches/{$original->id}", [
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T08:30:00+09:00',
            'reason' => '管理者による訂正',
        ])->assertSuccessful();

        $corrected = $this->punchOf($employee);
        $this->assertSame($employee->id, $corrected->user_id);
        $this->assertSame($admin->id, $corrected->actor_user_id);
    }
}
