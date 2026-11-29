<?php

namespace Tests\Feature\SpecialLeave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveType;
use App\Domain\SpecialLeave\Commands\UpdateSpecialLeaveType;
use App\Models\SpecialLeaveType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 特別休暇の種別(special_leave_types)は、ReadModelを空にして再生(作り直し)しても同じ内容になること。
 * 実際に全テーブルを空にして再生するので DatabaseMigrations を使う(SpecialLeaveGrantRuleRebuildTest と同じ形)。
 */
class SpecialLeaveTypeRebuildTest extends TestCase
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
        return SpecialLeaveType::query()->orderBy('id')->get()->map(fn (SpecialLeaveType $type) => [
            'id' => (string) $type->id,
            'name' => $type->name,
            'is_active' => $type->is_active,
            'requires_grant' => $type->requires_grant,
            'created_at' => (string) $type->created_at,
            'updated_at' => (string) $type->updated_at,
        ])->all();
    }

    public function test_the_types_are_the_same_after_a_rebuild_and_created_at_stays_the_event_time(): void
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

        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($before, $this->snapshot(), '繰り返し作り直しても同じ');
    }

    public function test_the_types_table_is_listed_as_a_rebuild_target(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        $this->assertArrayHasKey('special_leave_types', $tables);
    }
}
