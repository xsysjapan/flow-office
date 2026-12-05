<?php

namespace Tests\Feature\Attendance;

use App\Domain\Attendance\Aggregates\AttendanceDayAggregate;
use App\Models\AttendanceBreak;
use App\Models\AttendanceDailyCalculation;
use App\Models\AttendanceDay;
use App\Models\AttendanceLeaveSegment;
use App\Models\AttendanceWeeklyOvertimeAllocation;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 日次勤怠の削除(`attendance_day.deleted`)で、子の行と派生の行が残らないことを確かめる
 * (docs/changesets/20261205-ci-mysql57-and-orphan-investigation、B11)。
 *
 * - 削除経路1: AttendanceDayProjector(attendance_breaks・attendance_leave_segments を明示的に消す)と、
 *   週次の配賦・日次計算の各Projector(attendance_weekly_overtime_allocations・attendance_daily_calculations)。
 * - 削除経路2: AbstractLeaveAttendanceRateProjector(休暇系の出勤率の表の行を消す。具象は有給・特別休暇)。
 *
 * FK有効・無効の両方で確かめる。PRAGMA foreign_keys はトランザクションの中では切り替えられないため、
 * `DatabaseMigrations`を使う(ReadModelRebuilderTest と同じ)。前提データは日次勤怠の作成API・集約のイベントで作る。
 */
class AttendanceDayDeletionCascadeTest extends TestCase
{
    use DatabaseMigrations;

    private const WORK_DATE = '2026-08-10';

    /**
     * `DatabaseMigrations`の migrate:rollback は SQLite で down() が失敗する既存の migration があるため使わない。
     * 代わりに migrate:fresh で作り、テストの後に db:wipe で空にする(ReadModelRebuilderTest と同じ)。
     */
    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh');
        $this->app[Kernel::class]->setArtisan(null);

        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('db:wipe');
            RefreshDatabaseState::$migrated = false;
        });
    }

    public function test_deleting_a_day_leaves_no_children_or_derived_rows_with_foreign_keys_on(): void
    {
        $this->assertSame(1, $this->foreignKeysPragma(), 'テストの前提: SQLite の外部キーが有効であること');

        [$employee, $dayId] = $this->createDayWithChildren();

        $this->deleteDay($employee, $dayId);

        $this->assertNoRowsLeftFor($dayId);
    }

    public function test_deleting_a_day_leaves_no_children_or_derived_rows_with_foreign_keys_off(): void
    {
        DB::statement('PRAGMA foreign_keys = OFF');

        try {
            $this->assertSame(0, $this->foreignKeysPragma(), 'テストの前提: SQLite の外部キーが無効であること');

            [$employee, $dayId] = $this->createDayWithChildren();

            $this->deleteDay($employee, $dayId);

            $this->assertNoRowsLeftFor($dayId);
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }
    }

    private function foreignKeysPragma(): int
    {
        return (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys;
    }

    /**
     * 子の行(休憩・休暇区間・日次計算・週次の配賦)と、休暇系の出勤率の行を持つ日次勤怠を作る。
     *
     * @return array{0: User, 1: string} 利用者と勤怠日のID
     */
    private function createDayWithChildren(): array
    {
        $employee = User::factory()->create();
        $workDate = self::WORK_DATE;

        $dayId = $this->actingAs($employee)->postJson('/api/attendance/days', [
            'user_id' => $employee->id,
            'work_date' => $workDate,
            'actual_start_at' => "{$workDate}T09:00:00+09:00",
            'actual_end_at' => "{$workDate}T18:00:00+09:00",
            'breaks' => [['start' => "{$workDate}T12:00:00+09:00", 'end' => "{$workDate}T13:00:00+09:00"]],
            'leave_segments' => [['start' => "{$workDate}T15:00:00+09:00", 'end' => "{$workDate}T15:30:00+09:00", 'note' => '中抜け']],
            'reason' => '削除時に子の行が残らないことを確かめるための出勤日',
        ])->assertCreated()->json('id');

        // 週次の配賦は、週次の自動配賦と同じイベント(AttendanceWeeklyOvertimeAllocated)を集約から記録する。
        // AllocateWeeklyOvertime コマンドは週の超過時間が無い日を拒否するため、ここでは使わない。
        AttendanceDayAggregate::retrieve($dayId)
            ->allocateWeeklyOvertime($workDate, 0, 60, 0, 0, $employee->id)
            ->persist();

        // 前提の確認: 子の行と休暇系の出勤率の行が実際にできていること(無いまま「残らない」を確かめても意味が無い)。
        $this->assertSame(1, AttendanceBreak::query()->where('attendance_day_id', $dayId)->count());
        $this->assertSame(1, AttendanceLeaveSegment::query()->where('attendance_day_id', $dayId)->count());
        $this->assertSame(1, AttendanceDailyCalculation::query()->where('attendance_day_id', $dayId)->count());
        $this->assertSame(1, AttendanceWeeklyOvertimeAllocation::query()->where('attendance_day_id', $dayId)->count());
        $this->assertTrue(DB::table('leave_attendance_rate_attendance_days')->where('id', $dayId)->exists());
        $this->assertTrue(DB::table('special_leave_attendance_rate_attendance_days')->where('id', $dayId)->exists());

        return [$employee, $dayId];
    }

    private function deleteDay(User $employee, string $dayId): void
    {
        $this->actingAs($employee)->deleteJson("/api/attendance/days/{$dayId}", [
            'reason' => '削除経路の子行テスト',
        ])->assertOk();
    }

    private function assertNoRowsLeftFor(string $dayId): void
    {
        $this->assertNull(AttendanceDay::query()->find($dayId));
        $this->assertSame(0, AttendanceBreak::query()->where('attendance_day_id', $dayId)->count());
        $this->assertSame(0, AttendanceLeaveSegment::query()->where('attendance_day_id', $dayId)->count());
        $this->assertSame(0, AttendanceDailyCalculation::query()->where('attendance_day_id', $dayId)->count());
        $this->assertSame(0, AttendanceWeeklyOvertimeAllocation::query()->where('attendance_day_id', $dayId)->count());
        $this->assertFalse(DB::table('leave_attendance_rate_attendance_days')->where('id', $dayId)->exists());
        $this->assertFalse(DB::table('special_leave_attendance_rate_attendance_days')->where('id', $dayId)->exists());
    }
}
