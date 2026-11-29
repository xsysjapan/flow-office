<?php

namespace Tests\Feature\SpecialLeave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveGrantRule;
use App\Models\Role;
use App\Models\SpecialLeaveGrantRule;
use App\Models\SpecialLeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\AssertsSingleTopLevelCommand;
use Tests\TestCase;
use Tests\Support\CreatesSpecialLeaveTypes;

/**
 * 特別休暇の付与ルールの作成(CreateSpecialLeaveGrantRule → special_leave_grant_rule.created → Projector)。
 * 既定値はHandlerで決めてイベントに全項目を書くこと、作成の検査(入力の形式・権限・422の文言)が変わらないこと、
 * 入口1回=1Commandを確かめる。
 */
class SpecialLeaveGrantRuleCreateTest extends TestCase
{
    use CreatesSpecialLeaveTypes;

    use AssertsSingleTopLevelCommand;
    use RefreshDatabase;

    private const EVENT = 'special_leave_grant_rule.created';

    private function type(): SpecialLeaveType
    {
        return $this->createSpecialLeaveType(['name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true]);
    }

    private function hr(): User
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));

        return $hr;
    }

    /** @return list<EloquentStoredEvent> */
    private function createdEvents(): array
    {
        return EloquentStoredEvent::query()->where('event_class', self::EVENT)->orderBy('id')->get()->all();
    }

    public function test_command_records_one_created_event_with_every_field_and_all_steps(): void
    {
        $type = $this->type();

        $rule = app(CommandBus::class)->dispatch(new CreateSpecialLeaveGrantRule(
            specialLeaveTypeId: $type->id,
            name: '誕生日休暇',
            workStyleId: null,
            minAttendanceRate: 75,
            firstGrantAfterMonths: 6,
            grantCycleMonths: 24,
            expiresAfterMonths: 12,
            isActive: false,
            steps: [
                ['continuous_service_months' => 0, 'grant_days' => 1],
                ['continuous_service_months' => 12, 'grant_days' => 2],
            ],
            actorUserId: null,
        ));

        $events = $this->createdEvents();
        $this->assertCount(1, $events);
        $this->assertSame($rule->id, $events[0]->aggregate_uuid);
        $this->assertTrue(Str::isUuid($rule->id));

        $properties = $events[0]->event_properties;
        $this->assertSame($type->id, $properties['specialLeaveTypeId']);
        $this->assertSame('誕生日休暇', $properties['name']);
        $this->assertNull($properties['workStyleId']);
        $this->assertSame(75, $properties['minAttendanceRate']);
        $this->assertSame(6, $properties['firstGrantAfterMonths']);
        $this->assertSame(24, $properties['grantCycleMonths']);
        $this->assertSame(12, $properties['expiresAfterMonths']);
        $this->assertFalse($properties['isActive']);
        $this->assertNull($properties['actorUserId']);
        $this->assertSame([
            ['continuous_service_months' => 0, 'grant_days' => 1],
            ['continuous_service_months' => 12, 'grant_days' => 2],
        ], $properties['steps']);
    }

    public function test_projector_writes_the_rule_row_and_its_steps_from_the_event(): void
    {
        $type = $this->type();

        $rule = app(CommandBus::class)->dispatch(new CreateSpecialLeaveGrantRule(
            specialLeaveTypeId: $type->id,
            name: '誕生日休暇',
            workStyleId: null,
            minAttendanceRate: 75,
            firstGrantAfterMonths: 6,
            grantCycleMonths: 24,
            expiresAfterMonths: 12,
            isActive: false,
            steps: [
                ['continuous_service_months' => 0, 'grant_days' => 1],
                ['continuous_service_months' => 12, 'grant_days' => 2],
            ],
            actorUserId: null,
        ));

        $row = SpecialLeaveGrantRule::query()->findOrFail($rule->id);
        $this->assertSame($type->id, $row->special_leave_type_id);
        $this->assertSame('誕生日休暇', $row->name);
        $this->assertNull($row->work_style_id);
        $this->assertSame(75, $row->min_attendance_rate);
        $this->assertSame(6, $row->first_grant_after_months);
        $this->assertSame(24, $row->grant_cycle_months);
        $this->assertSame(12, $row->expires_after_months);
        $this->assertFalse($row->is_active);

        $steps = $row->steps()->get()->map(fn ($step) => [
            'continuous_service_months' => $step->continuous_service_months,
            'grant_days' => $step->grant_days,
        ])->all();
        $this->assertSame([
            ['continuous_service_months' => 0, 'grant_days' => 1],
            ['continuous_service_months' => 12, 'grant_days' => 2],
        ], $steps);
    }

    public function test_the_handler_decides_the_defaults_and_writes_them_into_the_event(): void
    {
        $type = $this->type();

        $rule = app(CommandBus::class)->dispatch(new CreateSpecialLeaveGrantRule(
            specialLeaveTypeId: $type->id,
            name: '全社員',
            workStyleId: null,
            minAttendanceRate: null,
            firstGrantAfterMonths: null,
            grantCycleMonths: null,
            expiresAfterMonths: null,
            isActive: null,
            steps: [],
            actorUserId: null,
        ));

        $properties = $this->createdEvents()[0]->event_properties;
        $this->assertSame(80, $properties['minAttendanceRate']);
        $this->assertSame(0, $properties['firstGrantAfterMonths']);
        $this->assertSame(12, $properties['grantCycleMonths']);
        $this->assertNull($properties['expiresAfterMonths']);
        $this->assertTrue($properties['isActive']);
        $this->assertSame([], $properties['steps']);

        $row = SpecialLeaveGrantRule::query()->findOrFail($rule->id);
        $this->assertSame(80, $row->min_attendance_rate);
        $this->assertSame(0, $row->first_grant_after_months);
        $this->assertSame(12, $row->grant_cycle_months);
        $this->assertNull($row->expires_after_months);
        $this->assertTrue($row->is_active);
        $this->assertCount(0, $row->steps);
    }

    public function test_each_creation_is_a_separate_rule_with_its_own_uuid(): void
    {
        $type = $this->type();
        $bus = app(CommandBus::class);

        $first = $bus->dispatch(new CreateSpecialLeaveGrantRule($type->id, '全社員', null, null, null, null, null, null, [], null));
        $second = $bus->dispatch(new CreateSpecialLeaveGrantRule($type->id, '全社員', null, null, null, null, null, null, [], null));

        $this->assertNotSame($first->id, $second->id);
        $this->assertTrue(Str::isUuid($first->id));
        $this->assertTrue(Str::isUuid($second->id));
        $this->assertCount(2, $this->createdEvents());
    }

    public function test_http_store_creates_the_rule_and_returns_201_with_the_uuid_id(): void
    {
        $type = $this->type();
        $hr = $this->hr();

        $response = $this->actingAs($hr)->postJson('/api/special-leave/grant-rules', [
            'special_leave_type_id' => $type->id,
            'name' => '勤続手当',
            'min_attendance_rate' => 70,
            'first_grant_after_months' => 0,
            'grant_cycle_months' => 12,
            'expires_after_months' => 6,
            'is_active' => true,
            'steps' => [
                ['continuous_service_months' => 0, 'grant_days' => 1],
                ['continuous_service_months' => 6, 'grant_days' => 3],
            ],
        ]);

        $response->assertCreated();
        $id = $response->json('id');
        $this->assertIsString($id);
        $this->assertTrue(Str::isUuid($id));
        $this->assertSame('勤続手当', $response->json('name'));
        $this->assertSame(70, $response->json('min_attendance_rate'));
        $this->assertSame(6, $response->json('expires_after_months'));
        $this->assertSame([
            ['continuous_service_months' => 0, 'grant_days' => 1],
            ['continuous_service_months' => 6, 'grant_days' => 3],
        ], $response->json('steps'));

        $this->assertSame($id, SpecialLeaveGrantRule::query()->firstOrFail()->id);
        $this->assertSame((string) $hr->id, $this->createdEvents()[0]->event_properties['actorUserId']);
    }

    public function test_http_store_keeps_the_existing_validation_messages_and_records_nothing_on_error(): void
    {
        $type = $this->type();
        $hr = $this->hr();

        $this->actingAs($hr)->postJson('/api/special-leave/grant-rules', [
            'special_leave_type_id' => $type->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['name']);

        $this->actingAs($hr)->postJson('/api/special-leave/grant-rules', [
            'special_leave_type_id' => 999999,
            'name' => '存在しない種別',
        ])->assertUnprocessable()->assertJsonValidationErrors(['special_leave_type_id']);

        $this->actingAs($hr)->postJson('/api/special-leave/grant-rules', [
            'special_leave_type_id' => $type->id,
            'name' => '率の範囲外',
            'min_attendance_rate' => 101,
        ])->assertUnprocessable()->assertJsonValidationErrors(['min_attendance_rate']);

        $this->actingAs($hr)->postJson('/api/special-leave/grant-rules', [
            'special_leave_type_id' => $type->id,
            'name' => '段の付与日数なし',
            'steps' => [['continuous_service_months' => 0]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['steps.0.grant_days']);

        $this->assertSame(0, SpecialLeaveGrantRule::query()->count());
        $this->assertCount(0, $this->createdEvents());
    }

    public function test_http_store_requires_the_leave_management_permission(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/special-leave/grant-rules', [
            'special_leave_type_id' => $this->type()->id,
            'name' => '権限なし',
        ])->assertForbidden();

        $this->assertCount(0, $this->createdEvents());
    }

    public function test_http_store_is_a_single_top_level_command(): void
    {
        $type = $this->type();
        $hr = $this->hr();

        $bus = $this->recordCommands();
        $this->actingAs($hr)->postJson('/api/special-leave/grant-rules', [
            'special_leave_type_id' => $type->id,
            'name' => '単独のCommand',
            'steps' => [['continuous_service_months' => 0, 'grant_days' => 1]],
        ])->assertCreated();

        $this->assertSingleTopLevelCommand($bus, CreateSpecialLeaveGrantRule::class);
    }
}
