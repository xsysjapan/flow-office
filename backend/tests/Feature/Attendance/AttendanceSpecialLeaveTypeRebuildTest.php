<?php

namespace Tests\Feature\Attendance;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveType;
use App\Domain\SpecialLeave\Commands\UpdateSpecialLeaveType;
use App\Models\AttendanceSpecialLeaveType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 勤怠側の特別休暇の種別の読み取りビュー(attendance_special_leave_types)は、ReadModelを空にして再生(作り直し)しても
 * 同じ内容になること。作り直しの対象の一覧に入ること。再実行しても差分が0であること。
 * 実際に全テーブルを空にして再生するので DatabaseMigrations を使う(SpecialLeaveTypeRebuildTest と同じ形)。
 */
class AttendanceSpecialLeaveTypeRebuildTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRebuildHeartbeat();
        $this->seedAccessControl();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function snapshot(): array
    {
        return AttendanceSpecialLeaveType::query()->orderBy('id')->get()->map(fn (AttendanceSpecialLeaveType $type) => [
            'id' => (string) $type->id,
            'name' => $type->name,
            'is_active' => $type->is_active,
            'requires_grant' => $type->requires_grant,
            'created_at' => (string) $type->created_at,
            'updated_at' => (string) $type->updated_at,
        ])->all();
    }

    public function test_the_attendance_view_is_the_same_after_a_rebuild_and_the_times_stay_the_event_times(): void
    {
        $bus = app(CommandBus::class);
        Carbon::setTestNow('2026-05-01 09:00:00');
        $first = $bus->dispatch(new CreateSpecialLeaveType('誕生日休暇', null, null));
        Carbon::setTestNow('2026-05-03 10:00:00');
        $bus->dispatch(new UpdateSpecialLeaveType((string) $first->id, '誕生日休暇(改)', false, null));
        Carbon::setTestNow('2026-05-04 11:00:00');
        $bus->dispatch(new CreateSpecialLeaveType('代休', true, false));
        Carbon::setTestNow();

        $before = $this->snapshot();
        $this->assertCount(2, $before);

        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_second_rebuild_changes_no_table_for_the_attendance_view(): void
    {
        Carbon::setTestNow('2026-05-01 09:00:00');
        app(CommandBus::class)->dispatch(new CreateSpecialLeaveType('誕生日休暇', true, true));
        Carbon::setTestNow();

        (new ReadModelRebuilder)->rebuild(false);
        $summary = (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame(0, $summary['changed_tables'], '再実行しても差分が0');
    }

    public function test_the_attendance_view_is_listed_as_a_rebuild_target_from_the_attendance_projector(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        $this->assertArrayHasKey('attendance_special_leave_types', $tables);
        $this->assertContains('Attendance/Projectors/AttendanceSpecialLeaveTypeProjector.php', $tables['attendance_special_leave_types']);
    }
}
