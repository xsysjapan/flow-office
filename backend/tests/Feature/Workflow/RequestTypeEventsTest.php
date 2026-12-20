<?php

namespace Tests\Feature\Workflow;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Workflow\Commands\CreateRequestType;
use App\Domain\Workflow\Commands\UpdateRequestType;
use App\Domain\Workflow\Support\RequestTypeIds;
use App\Models\RequestType;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowRequest;
use Database\Seeders\RequestTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssertsSingleTopLevelCommand;
use Tests\Support\CreatesRequestTypes;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 申請種別はイベント(request_type.created・updated)で記録し、request_types はProjectorだけが書く(原則1・2)。
 * 作成・更新・無効化・code の変更の拒否・同じ code の再作成の拒否・権限・入口1回=1Command・起票イベントの requestTypeId がUUID・
 * 起票後にマスタを変えても過去の申請の設定が変わらないことを確かめる。
 */
class RequestTypeEventsTest extends TestCase
{
    use GrantsApprovalPermission;
    use AssertsSingleTopLevelCommand;
    use CreatesRequestTypes;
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
    private function eventClassesOf(string $id): array
    {
        return DB::table('stored_events')->where('aggregate_uuid', $id)->orderBy('id')->pluck('event_class')->all();
    }

    /** @return list<array<string, mixed>> */
    private function payloadsOf(string $id): array
    {
        return DB::table('stored_events')->where('aggregate_uuid', $id)->orderBy('id')->get()
            ->map(fn ($row) => json_decode((string) $row->event_properties, true))
            ->all();
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'システム管理者']));

        return $admin;
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'business_card',
            'name' => '名刺申請',
            'description' => '名刺の申請',
            'form_schema' => [['key' => 'quantity', 'label' => '枚数', 'type' => 'number', 'required' => true]],
            'requires_backoffice_task' => true,
            'backoffice_task_type' => 'business_card',
            'backoffice_department' => '総務部',
            'allowed_status_transitions' => ['not_started' => ['in_review']],
        ], $overrides);
    }

    public function test_create_records_an_event_and_the_row_gets_the_code_based_uuid_and_the_event_time(): void
    {
        Carbon::setTestNow('2026-12-05 09:00:00');

        $type = $this->createRequestType($this->payload());

        $id = RequestTypeIds::uuid('business_card');
        $this->assertSame($id, (string) $type->id);
        $this->assertTrue(Str::isUuid($id));
        $this->assertSame(['request_type.created'], $this->eventClassesOf($id));
        $row = RequestType::query()->findOrFail($id);
        $this->assertSame('名刺申請', $row->name);
        $this->assertTrue($row->requires_backoffice_task);
        $this->assertFalse($row->requires_attachment, '省略した項目は既定値(添付不要)');
        $this->assertTrue($row->is_active, '省略した項目は既定値(有効)');
        $this->assertSame(['not_started' => ['in_review']], $row->allowed_status_transitions);
        $this->assertSame('2026-12-05 09:00:00', (string) $row->created_at);
        $this->assertSame('2026-12-05 09:00:00', (string) $row->updated_at);
    }

    public function test_the_created_event_carries_every_value_with_the_defaults_and_no_export_amount_field(): void
    {
        $this->createRequestType(['code' => 'general_request', 'name' => '一般申請']);

        $this->assertSame([[
            'code' => 'general_request',
            'name' => '一般申請',
            'description' => null,
            'formSchema' => [],
            'requiresAttachment' => false,
            'attachmentMaxSizeKb' => null,
            'attachmentAllowedExtensions' => null,
            'eligibleRoleCodes' => null,
            'requiresBackofficeTask' => false,
            'backofficeTaskType' => null,
            'backofficeDepartment' => null,
            'allowedStatusTransitions' => null,
            'isActive' => true,
        ]], $this->payloadsOf(RequestTypeIds::uuid('general_request')));
    }

    public function test_creating_the_same_code_again_is_rejected_and_nothing_more_is_recorded(): void
    {
        $this->createRequestType($this->payload());

        try {
            $this->createRequestType($this->payload(['name' => '別の名前']));
            $this->fail('同じ code の再作成は拒否される');
        } catch (DomainRuleException $e) {
            $this->assertSame('同じコードの申請種別が既にあります。', $e->getMessage());
        }

        $this->assertSame(['request_type.created'], $this->eventClassesOf(RequestTypeIds::uuid('business_card')));
        $this->assertSame('名刺申請', RequestType::query()->where('code', 'business_card')->value('name'));
    }

    public function test_update_keeps_the_omitted_values_and_moves_only_the_updated_at(): void
    {
        Carbon::setTestNow('2026-12-05 09:00:00');
        $type = $this->createRequestType($this->payload());

        Carbon::setTestNow('2026-12-10 18:30:00');
        $this->bus()->dispatch(new UpdateRequestType((string) $type->id, ['name' => '名刺申請(改)']));

        $row = RequestType::query()->findOrFail($type->id);
        $this->assertSame('名刺申請(改)', $row->name);
        $this->assertSame('business_card', $row->code);
        $this->assertSame('総務部', $row->backoffice_department, '省略した項目は維持する');
        $this->assertSame('2026-12-05 09:00:00', (string) $row->created_at);
        $this->assertSame('2026-12-10 18:30:00', (string) $row->updated_at);
        $this->assertSame('総務部', $this->payloadsOf((string) $type->id)[1]['backofficeDepartment'], 'updated は省略した項目も全項目を持つ');
    }

    public function test_deactivating_and_reactivating_are_updates_and_every_change_stays_in_the_history(): void
    {
        $type = $this->createRequestType($this->payload());
        $this->bus()->dispatch(new UpdateRequestType((string) $type->id, ['isActive' => false]));
        $this->assertFalse(RequestType::query()->findOrFail($type->id)->is_active);
        $this->bus()->dispatch(new UpdateRequestType((string) $type->id, ['isActive' => true, 'description' => null]));

        $this->assertSame(
            ['request_type.created', 'request_type.updated', 'request_type.updated'],
            $this->eventClassesOf((string) $type->id),
        );
        $payloads = $this->payloadsOf((string) $type->id);
        $this->assertTrue($payloads[0]['isActive'], '過去のイベントは書き換えない');
        $this->assertFalse($payloads[1]['isActive']);
        $this->assertSame('名刺の申請', $payloads[1]['description']);
        $this->assertTrue($payloads[2]['isActive']);
        $this->assertNull(RequestType::query()->findOrFail($type->id)->description);
    }

    public function test_changing_the_code_is_rejected_and_nothing_is_recorded(): void
    {
        $type = $this->createRequestType($this->payload());

        try {
            $this->bus()->dispatch(new UpdateRequestType((string) $type->id, ['name' => '名前'], code: 'renamed'));
            $this->fail('code の変更は拒否される');
        } catch (DomainRuleException) {
            $this->assertSame(['request_type.created'], $this->eventClassesOf((string) $type->id));
            $this->assertSame('business_card', RequestType::query()->findOrFail($type->id)->code);
        }
    }

    public function test_updating_an_unknown_type_is_rejected_and_nothing_is_recorded(): void
    {
        $unknown = (string) Str::uuid();

        try {
            $this->bus()->dispatch(new UpdateRequestType($unknown, ['name' => '存在しない']));
            $this->fail('存在しない種別の更新は拒否される');
        } catch (DomainRuleException) {
            $this->assertSame(0, DB::table('stored_events')->count());
            $this->assertSame(0, RequestType::query()->count());
        }
    }

    public function test_the_api_creates_and_updates_with_a_single_command_each(): void
    {
        $admin = $this->admin();

        $bus = $this->recordCommands();
        $created = $this->actingAs($admin)->postJson('/api/admin/request-types', $this->payload());
        $created->assertCreated();
        $this->assertSingleTopLevelCommand($bus, CreateRequestType::class);
        $id = (string) $created->json('id');
        $this->assertSame(RequestTypeIds::uuid('business_card'), $id);
        $created->assertJsonPath('code', 'business_card');
        $created->assertJsonPath('is_active', true);

        $bus = $this->recordCommands();
        $updated = $this->actingAs($admin)->putJson("/api/admin/request-types/{$id}", [
            'code' => 'business_card', 'name' => '名刺申請(改)', 'form_schema' => [], 'is_active' => false,
        ]);
        $updated->assertOk();
        $this->assertSingleTopLevelCommand($bus, UpdateRequestType::class);
        $updated->assertJsonPath('id', $id);
        $updated->assertJsonPath('name', '名刺申請(改)');
        $updated->assertJsonPath('is_active', false);
        $updated->assertJsonPath('backoffice_department', '総務部');
        $this->assertArrayNotHasKey('export_amount_field', $updated->json());
        $this->assertSame(['request_type.created', 'request_type.updated'], $this->eventClassesOf($id));
    }

    public function test_the_api_rejects_a_duplicate_code_and_a_code_change_with_422(): void
    {
        $admin = $this->admin();
        $created = $this->actingAs($admin)->postJson('/api/admin/request-types', $this->payload())->assertCreated();
        $id = (string) $created->json('id');

        $this->actingAs($admin)->postJson('/api/admin/request-types', $this->payload(['name' => '二重']))->assertUnprocessable();
        $this->actingAs($admin)->putJson("/api/admin/request-types/{$id}", [
            'code' => 'renamed', 'name' => '名前', 'form_schema' => [],
        ])->assertUnprocessable();

        $this->assertSame(['request_type.created'], $this->eventClassesOf($id));
        $this->assertSame(1, RequestType::query()->count());
    }

    public function test_the_api_rejects_invalid_input_without_recording_anything(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/api/admin/request-types', $this->payload(['name' => '']))->assertUnprocessable();
        $this->actingAs($admin)->postJson('/api/admin/request-types', ['code' => 'x', 'name' => 'x'])->assertUnprocessable();

        $this->assertSame(0, DB::table('stored_events')->count());
    }

    public function test_only_users_with_the_manage_permission_can_create_or_update(): void
    {
        $employee = User::factory()->create();
        $type = $this->createRequestType($this->payload());

        $this->actingAs($employee)->postJson('/api/admin/request-types', $this->payload(['code' => 'other']))->assertForbidden();
        $this->actingAs($employee)->putJson("/api/admin/request-types/{$type->id}", [
            'name' => '改ざん', 'form_schema' => [],
        ])->assertForbidden();

        $this->assertSame(['request_type.created'], $this->eventClassesOf((string) $type->id));
        $this->assertSame('名刺申請', RequestType::query()->findOrFail($type->id)->name);
    }

    public function test_a_drafted_request_records_the_uuid_and_a_later_master_change_does_not_change_the_past_request(): void
    {
        $type = $this->createRequestType($this->payload());
        $applicant = User::factory()->create();
        $approver = $this->createApprover();

        $drafted = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => 'business_card', 'title' => '名刺', 'form_data' => ['quantity' => 100], 'approver_user_id' => $approver->id,
        ])->assertCreated();
        $workflowRequestId = (string) $drafted->json('id');

        $event = DB::table('stored_events')->where('aggregate_uuid', $workflowRequestId)->where('event_class', 'workflow_request.drafted')->first();
        $before = json_decode((string) $event->event_properties, true);
        $this->assertSame(RequestTypeIds::uuid('business_card'), $before['requestTypeId']);
        $this->assertSame('business_card', $before['requestTypeCode']);
        $this->assertSame(RequestTypeIds::uuid('business_card'), WorkflowRequest::query()->findOrFail($workflowRequestId)->request_type_id);

        // 起票の後にマスタを変える(名前・遷移・部署・無効化)。
        $this->bus()->dispatch(new UpdateRequestType((string) $type->id, [
            'name' => '名刺申請(改)', 'backofficeDepartment' => '人事部', 'allowedStatusTransitions' => null, 'isActive' => false,
        ]));

        $after = json_decode((string) DB::table('stored_events')->where('id', $event->id)->value('event_properties'), true);
        $this->assertSame($before, $after, '過去の起票イベントは変わらない');
        $this->assertSame('名刺申請', $after['backofficeTaskSettings']['requestTypeName']);
        $this->assertSame('総務部', $after['backofficeTaskSettings']['assignedDepartment']);
        $this->assertSame(['not_started' => ['in_review']], $after['backofficeTaskSettings']['allowedStatusTransitions']);
        $this->assertSame(RequestTypeIds::uuid('business_card'), WorkflowRequest::query()->findOrFail($workflowRequestId)->request_type_id);
    }

    public function test_the_seeder_creates_the_types_with_events_and_is_idempotent(): void
    {
        $this->seed(RequestTypeSeeder::class);
        $this->seed(RequestTypeSeeder::class);

        $this->assertSame(7, RequestType::query()->count());
        $this->assertSame(7, DB::table('stored_events')->where('event_class', 'request_type.created')->count());
        $this->assertSame(RequestTypeIds::uuid('asset_loan'), RequestType::query()->where('code', 'asset_loan')->value('id'));
    }

    public function test_the_command_validation_results_use_the_command_defaults(): void
    {
        $type = $this->bus()->dispatch(new CreateRequestType(code: 'minimal', name: '最小', formSchema: []));

        $this->assertInstanceOf(RequestType::class, $type);
        $this->assertTrue($type->is_active);
        $this->assertFalse($type->requires_backoffice_task);
    }
}
