<?php

namespace Tests\Unit\Attendance;

use App\Domain\Attendance\Projectors\AttendanceSpecialLeaveTypeProjector;
use App\Domain\SpecialLeave\Events\SpecialLeaveTypeCreated;
use App\Domain\SpecialLeave\Events\SpecialLeaveTypeUpdated;
use App\Models\AttendanceSpecialLeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * 勤怠側の特別休暇の種別の読み取りビュー(attendance_special_leave_types)を作るProjectorの検査。
 * イベントを直接Projectorへ渡す(ReadModelへ直接書かない。イベントから作る)。特別休暇の表は読まず・書かない。
 */
class AttendanceSpecialLeaveTypeProjectorTest extends TestCase
{
    use RefreshDatabase;

    private function created(string $id, string $name, bool $isActive, bool $requiresGrant, string $at): SpecialLeaveTypeCreated
    {
        return (new SpecialLeaveTypeCreated($name, $isActive, $requiresGrant))
            ->setAggregateRootUuid($id)
            ->setCreatedAt(CarbonImmutable::parse($at));
    }

    private function updated(string $id, string $name, bool $isActive, bool $requiresGrant, string $at): SpecialLeaveTypeUpdated
    {
        return (new SpecialLeaveTypeUpdated($name, $isActive, $requiresGrant))
            ->setAggregateRootUuid($id)
            ->setCreatedAt(CarbonImmutable::parse($at));
    }

    private function projector(): AttendanceSpecialLeaveTypeProjector
    {
        return app(AttendanceSpecialLeaveTypeProjector::class);
    }

    public function test_created_writes_every_field_and_the_event_time_and_never_touches_the_special_leave_table(): void
    {
        $id = (string) Str::uuid();

        $this->projector()->onSpecialLeaveTypeCreated($this->created($id, '誕生日休暇', true, false, '2026-05-01 09:00:00'));

        $type = AttendanceSpecialLeaveType::query()->findOrFail($id);
        $this->assertSame('誕生日休暇', $type->name);
        $this->assertTrue($type->is_active);
        $this->assertFalse($type->requires_grant);
        $this->assertSame('2026-05-01 09:00:00', $type->created_at->toDateTimeString());
        $this->assertSame('2026-05-01 09:00:00', $type->updated_at->toDateTimeString());
        $this->assertSame(0, DB::table('special_leave_types')->count(), '特別休暇の表には書かない');
    }

    public function test_updated_changes_the_fields_and_keeps_created_at(): void
    {
        $id = (string) Str::uuid();
        $this->projector()->onSpecialLeaveTypeCreated($this->created($id, '誕生日休暇', true, false, '2026-05-01 09:00:00'));

        $this->projector()->onSpecialLeaveTypeUpdated($this->updated($id, '誕生日休暇(改)', false, true, '2026-05-03 10:00:00'));

        $type = AttendanceSpecialLeaveType::query()->findOrFail($id);
        $this->assertSame('誕生日休暇(改)', $type->name);
        $this->assertFalse($type->is_active);
        $this->assertTrue($type->requires_grant);
        $this->assertSame('2026-05-01 09:00:00', $type->created_at->toDateTimeString());
        $this->assertSame('2026-05-03 10:00:00', $type->updated_at->toDateTimeString());
    }

    public function test_a_second_created_for_the_same_type_is_an_upsert_and_keeps_one_row(): void
    {
        $id = (string) Str::uuid();
        $this->projector()->onSpecialLeaveTypeCreated($this->created($id, '夏季休暇', true, true, '2026-05-01 09:00:00'));

        $this->projector()->onSpecialLeaveTypeCreated($this->created($id, '夏季休暇(再)', true, false, '2026-05-02 09:00:00'));

        $this->assertSame(1, AttendanceSpecialLeaveType::query()->count());
        $type = AttendanceSpecialLeaveType::query()->findOrFail($id);
        $this->assertSame('夏季休暇(再)', $type->name);
        $this->assertFalse($type->requires_grant);
        $this->assertSame('2026-05-01 09:00:00', $type->created_at->toDateTimeString(), '作成日時は最初のイベントの発生時刻のまま');
    }

    public function test_an_update_before_the_creation_does_nothing_and_does_not_fail(): void
    {
        $id = (string) Str::uuid();

        $this->projector()->onSpecialLeaveTypeUpdated($this->updated($id, '先に来た更新', false, false, '2026-05-03 10:00:00'));

        $this->assertSame(0, AttendanceSpecialLeaveType::query()->count(), '行が無い更新は何もしない');

        $this->projector()->onSpecialLeaveTypeCreated($this->created($id, '誕生日休暇', true, true, '2026-05-01 09:00:00'));

        $type = AttendanceSpecialLeaveType::query()->findOrFail($id);
        $this->assertSame('誕生日休暇', $type->name);
        $this->assertTrue($type->requires_grant);
    }

    public function test_an_inactive_type_is_kept_so_its_name_can_still_be_read(): void
    {
        $id = (string) Str::uuid();

        $this->projector()->onSpecialLeaveTypeCreated($this->created($id, '無効な休暇', false, true, '2026-05-01 09:00:00'));

        $type = AttendanceSpecialLeaveType::query()->findOrFail($id);
        $this->assertSame('無効な休暇', $type->name);
        $this->assertFalse($type->is_active);
    }
}
