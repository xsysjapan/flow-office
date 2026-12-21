<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceDay;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DELETE /attendance/days/{attendanceDay} を限定トークン(連携)で呼ぶときの許可範囲。
 * ability:attendance:self:update を持つ限定トークンは本人の日次を削除でき、他人の日次は403、
 * abilityが無い限定トークンは403になること(MCPのdelete_attendance_day_draftが連携を失効させないため)。
 */
class AttendanceDayDeleteLimitedTokenTest extends TestCase
{
    use RefreshDatabase;

    private const WORK_DATE = '2026-07-09';

    /**
     * 連携を登録し、そのトークンを返す(登録はテストの基礎として従業員のセッションで行う)。
     *
     * @param  array<int, string>  $scopes
     */
    private function limitedToken(User $owner, array $scopes): string
    {
        $this->actingAs($owner);
        $token = (string) $this->actingAs($owner)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::MCP_CLIENT,
            'client_name' => '日次削除の連携',
            'purpose' => '日次削除',
            'scopes' => $scopes,
        ])->assertCreated()->json('token');

        // actingAs()で残った認証状態を消し、以降はBearerトークンだけで呼ぶ。
        $this->app['auth']->forgetGuards();

        return $token;
    }

    /** 日次勤怠を1件作り、そのIDを返す(打刻から作る。UC-A015の既存テストと同じ手順)。 */
    private function dayOf(User $employee): string
    {
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
            'source' => 'web',
        ])->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_out',
            'punched_at' => self::WORK_DATE.'T18:00:00+09:00',
            'source' => 'web',
        ])->assertSuccessful();

        return (string) AttendanceDay::query()->where('user_id', $employee->id)->value('id');
    }

    public function test_a_limited_token_with_attendance_self_update_can_delete_its_own_day(): void
    {
        $employee = User::factory()->create();
        $dayId = $this->dayOf($employee);
        $token = $this->limitedToken($employee, [IntegrationScopeType::ATTENDANCE_SELF_UPDATE, IntegrationScopeType::PROFILE_SELF_READ]);

        $this->flushHeaders()->withToken($token)->deleteJson("/api/attendance/days/{$dayId}", [
            'reason' => '二重入力の削除',
        ])->assertOk();

        $this->assertNull(AttendanceDay::query()->find($dayId));
    }

    public function test_a_limited_token_cannot_delete_another_employees_day(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create();
        $dayId = $this->dayOf($other);
        $token = $this->limitedToken($employee, [IntegrationScopeType::ATTENDANCE_SELF_UPDATE, IntegrationScopeType::PROFILE_SELF_READ]);

        $this->flushHeaders()->withToken($token)->deleteJson("/api/attendance/days/{$dayId}", [
            'reason' => '他人の日次',
        ])->assertForbidden();

        $this->assertNotNull(AttendanceDay::query()->find($dayId));
    }

    public function test_a_limited_token_without_attendance_self_update_is_forbidden(): void
    {
        $employee = User::factory()->create();
        $dayId = $this->dayOf($employee);
        $token = $this->limitedToken($employee, [IntegrationScopeType::ATTENDANCE_SELF_READ, IntegrationScopeType::PROFILE_SELF_READ]);

        $this->flushHeaders()->withToken($token)->deleteJson("/api/attendance/days/{$dayId}", [
            'reason' => 'abilityなし',
        ])->assertForbidden();

        $this->assertNotNull(AttendanceDay::query()->find($dayId));
    }
}
