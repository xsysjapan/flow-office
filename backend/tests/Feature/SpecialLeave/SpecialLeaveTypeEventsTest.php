<?php

namespace Tests\Feature\SpecialLeave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveType;
use App\Domain\SpecialLeave\Commands\UpdateSpecialLeaveType;
use App\Models\Role;
use App\Models\SpecialLeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssertsSingleTopLevelCommand;
use Tests\TestCase;

/**
 * 特別休暇の種別はイベントで記録し、表はProjectorが書く(原則1・2)。
 * 作成・更新のイベント、Projectorの結果(created_atはイベントの発生時刻・updateで省略した項目は維持)、履歴、
 * 業務の拒否(名前が空・存在しない種別の更新)で何も記録されないこと、入口1回=1Commandを確かめる。
 */
class SpecialLeaveTypeEventsTest extends TestCase
{
    use AssertsSingleTopLevelCommand;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }

    /** @return list<string> */
    private function eventClassesOf(string $typeId): array
    {
        return DB::table('stored_events')->where('aggregate_uuid', $typeId)->orderBy('id')->pluck('event_class')->all();
    }

    /** @return list<array<string, mixed>> */
    private function payloadsOf(string $typeId): array
    {
        return DB::table('stored_events')->where('aggregate_uuid', $typeId)->orderBy('id')->get()
            ->map(fn ($row) => json_decode((string) $row->event_properties, true))
            ->all();
    }

    private function hrUser(): User
    {
        $hr = User::factory()->create();
        $role = Role::query()->firstOrCreate(['code' => Role::HR_STAFF], ['name' => '人事担当者']);
        $this->assignRole($hr, $role);

        return $hr;
    }

    public function test_create_records_an_event_and_the_row_gets_the_event_time(): void
    {
        Carbon::setTestNow('2026-11-02 09:00:00');

        $type = $this->bus()->dispatch(new CreateSpecialLeaveType('誕生日休暇', null, null));

        $this->assertInstanceOf(SpecialLeaveType::class, $type);
        $this->assertTrue(Str::isUuid((string) $type->id));
        $this->assertSame(['special_leave_type.created'], $this->eventClassesOf((string) $type->id));
        $row = SpecialLeaveType::query()->findOrFail($type->id);
        $this->assertSame('誕生日休暇', $row->name);
        $this->assertTrue($row->is_active);
        $this->assertTrue($row->requires_grant);
        $this->assertSame('2026-11-02 09:00:00', (string) $row->created_at);
        $this->assertSame('2026-11-02 09:00:00', (string) $row->updated_at);
    }

    public function test_the_created_event_carries_every_value_and_the_defaults_are_written_into_it(): void
    {
        $type = $this->bus()->dispatch(new CreateSpecialLeaveType('代休', null, false));

        $this->assertSame([['name' => '代休', 'isActive' => true, 'requiresGrant' => false]], $this->payloadsOf((string) $type->id));
    }

    public function test_the_explicit_flags_are_kept_on_create(): void
    {
        $type = $this->bus()->dispatch(new CreateSpecialLeaveType('廃止予定', false, true));

        $row = SpecialLeaveType::query()->findOrFail($type->id);
        $this->assertFalse($row->is_active);
        $this->assertTrue($row->requires_grant);
    }

    public function test_the_same_name_can_be_created_twice_as_two_types(): void
    {
        $first = $this->bus()->dispatch(new CreateSpecialLeaveType('慶弔休暇', null, null));
        $second = $this->bus()->dispatch(new CreateSpecialLeaveType('慶弔休暇', null, null));

        $this->assertNotSame((string) $first->id, (string) $second->id);
        $this->assertSame(2, SpecialLeaveType::query()->where('name', '慶弔休暇')->count());
    }

    public function test_update_keeps_the_omitted_values_and_moves_only_the_updated_at(): void
    {
        Carbon::setTestNow('2026-11-02 09:00:00');
        $type = $this->bus()->dispatch(new CreateSpecialLeaveType('リフレッシュ休暇', false, false));

        Carbon::setTestNow('2026-11-10 18:30:00');
        $this->bus()->dispatch(new UpdateSpecialLeaveType((string) $type->id, 'リフレッシュ休暇(改)', null, null));

        $row = SpecialLeaveType::query()->findOrFail($type->id);
        $this->assertSame('リフレッシュ休暇(改)', $row->name);
        $this->assertFalse($row->is_active, '省略した有効の項目は既存の値を維持する');
        $this->assertFalse($row->requires_grant, '省略した事前付与の項目は既存の値を維持する');
        $this->assertSame('2026-11-02 09:00:00', (string) $row->created_at);
        $this->assertSame('2026-11-10 18:30:00', (string) $row->updated_at);
        $this->assertSame(
            ['name' => 'リフレッシュ休暇(改)', 'isActive' => false, 'requiresGrant' => false],
            $this->payloadsOf((string) $type->id)[1],
            'updated のイベントは省略した項目も更新前の値で全項目を持つ',
        );
    }

    public function test_every_update_is_kept_in_the_history(): void
    {
        $type = $this->bus()->dispatch(new CreateSpecialLeaveType('誕生日休暇', null, null));
        $this->bus()->dispatch(new UpdateSpecialLeaveType((string) $type->id, '誕生日休暇(案)', true, false));
        $this->bus()->dispatch(new UpdateSpecialLeaveType((string) $type->id, '誕生日休暇', false, null));

        $this->assertSame(
            ['special_leave_type.created', 'special_leave_type.updated', 'special_leave_type.updated'],
            $this->eventClassesOf((string) $type->id),
        );
        $payloads = $this->payloadsOf((string) $type->id);
        $this->assertSame('誕生日休暇', $payloads[0]['name'], '過去のイベントは書き換えない');
        $this->assertSame(['name' => '誕生日休暇(案)', 'isActive' => true, 'requiresGrant' => false], $payloads[1]);
        $this->assertSame(['name' => '誕生日休暇', 'isActive' => false, 'requiresGrant' => false], $payloads[2]);
        $row = SpecialLeaveType::query()->findOrFail($type->id);
        $this->assertSame('誕生日休暇', $row->name);
        $this->assertFalse($row->is_active);
    }

    public function test_an_empty_name_is_rejected_and_nothing_is_recorded(): void
    {
        $this->expectException(DomainRuleException::class);

        try {
            $this->bus()->dispatch(new CreateSpecialLeaveType('   ', null, null));
        } finally {
            $this->assertSame(0, DB::table('stored_events')->count());
            $this->assertSame(0, SpecialLeaveType::query()->count());
        }
    }

    public function test_updating_an_unknown_type_is_rejected_and_nothing_is_recorded(): void
    {
        $unknownId = (string) Str::uuid();

        try {
            $this->bus()->dispatch(new UpdateSpecialLeaveType($unknownId, '存在しない', null, null));
            $this->fail('存在しない種別の更新は拒否される');
        } catch (DomainRuleException) {
            $this->assertSame(0, DB::table('stored_events')->where('aggregate_uuid', $unknownId)->count());
            $this->assertSame(0, SpecialLeaveType::query()->count());
        }
    }

    public function test_the_api_creates_and_updates_with_a_single_command_each(): void
    {
        $hr = $this->hrUser();

        $bus = $this->recordCommands();
        $created = $this->actingAs($hr)->postJson('/api/special-leave/types', ['name' => '誕生日休暇', 'requires_grant' => false]);
        $created->assertCreated();
        $this->assertSingleTopLevelCommand($bus, CreateSpecialLeaveType::class);
        $id = (string) $created->json('id');
        $this->assertTrue(Str::isUuid($id));
        $created->assertJsonPath('is_active', true);
        $created->assertJsonPath('requires_grant', false);

        $bus = $this->recordCommands();
        $updated = $this->actingAs($hr)->putJson("/api/special-leave/types/{$id}", ['name' => '誕生日休暇(改)']);
        $updated->assertOk();
        $this->assertSingleTopLevelCommand($bus, UpdateSpecialLeaveType::class);
        $updated->assertJsonPath('id', $id);
        $updated->assertJsonPath('name', '誕生日休暇(改)');
        $updated->assertJsonPath('requires_grant', false);
        $this->assertSame(['special_leave_type.created', 'special_leave_type.updated'], $this->eventClassesOf($id));
    }

    public function test_the_api_rejects_an_empty_name_without_recording_anything(): void
    {
        $hr = $this->hrUser();

        $this->actingAs($hr)->postJson('/api/special-leave/types', ['name' => ''])->assertUnprocessable();

        $this->assertSame(0, DB::table('stored_events')->count());
    }
}
