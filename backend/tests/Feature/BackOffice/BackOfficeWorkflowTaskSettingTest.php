<?php

namespace Tests\Feature\BackOffice;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Domain\Workflow\Support\BackOfficeTaskSettingsSnapshot;
use App\Models\BackOfficeTask;
use App\Models\BackOfficeWorkflowTaskSetting;
use App\Models\RequestType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesRequestTypes;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * バックオフィスのタスクは申請時点の申請種別マスタの値で作られ、遷移の判定も申請時点の遷移マスタで行う
 * (spec 論点3。承認時点のマスタの値を使わない。workflow_requests・request_types を読まない)。
 */
class BackOfficeWorkflowTaskSettingTest extends TestCase
{
    use GrantsApprovalPermission;
    use CreatesRequestTypes;
    use RefreshDatabase;

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }

    private function makeStaff(): User
    {
        $staff = User::factory()->create();
        $this->assignRole($staff, Role::query()->create(['code' => Role::ACCOUNTING_STAFF, 'name' => '経理担当者']));

        return $staff;
    }

    private function makeBusinessCardType(array $overrides = []): RequestType
    {
        return $this->createRequestType(array_merge([
            'code' => 'business_card', 'name' => '名刺申請', 'form_schema' => [], 'is_active' => true,
            'requires_backoffice_task' => true, 'backoffice_task_type' => 'business_card', 'backoffice_department' => '総務部',
            'allowed_status_transitions' => null,
        ], $overrides));
    }

    /** 起票 → 提出 → 承認(承認者まで通す)。承認の前に、マスタの変更を挟めるように申請の ID を返す。 */
    private function draftSubmitAndApprove(RequestType $requestType): string
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();
        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: $requestType->code,
            applicantUserId: $applicant->id,
            title: 'タクシー代',
            formData: ['amount' => 1000],
            approverUserId: $approver->id,
        ));
        $this->bus()->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $draft->id,
            submittedByUserId: $applicant->id,
            approverUserId: $approver->id,
        ));
        $this->bus()->dispatch(new ApproveWorkflowRequest(
            workflowRequestId: $draft->id,
            approvedByUserId: $approver->id,
        ));

        return $draft->id;
    }

    public function test_the_draft_event_carries_the_master_values_at_the_time_of_the_draft(): void
    {
        $requestType = $this->makeBusinessCardType(['allowed_status_transitions' => ['not_started' => ['in_review']]]);
        $draftId = $this->draftSubmitAndApprove($requestType);

        $this->assertSame([
            'requiresTask' => true,
            'taskType' => 'business_card',
            'assignedDepartment' => '総務部',
            'requestTypeName' => '名刺申請',
            'allowedStatusTransitions' => ['not_started' => ['in_review']],
        ], $this->draftedSettings($draftId));
    }

    public function test_the_history_of_a_draft_is_the_same_with_the_settings_in_the_event(): void
    {
        $this->makeBusinessCardType();
        $applicant = User::factory()->create();
        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'business_card',
            applicantUserId: $applicant->id,
            title: '履歴の確認',
            formData: [],
        ));

        // 履歴のProjectorは起票者・時刻・動作だけを使う(申請時点の設定は履歴の表示に影響しない)。
        $entries = DB::table('workflow_request_history_entries')->where('workflow_request_id', $draft->id)->get();
        $this->assertCount(1, $entries);
        $this->assertSame('drafted', $entries[0]->action);
        $this->assertSame($applicant->id, $entries[0]->actor_user_id);
        $this->assertNull($entries[0]->comment);
    }

    public function test_the_default_task_type_is_written_when_the_master_has_none(): void
    {
        $this->makeBusinessCardType(['code' => 'general_card', 'name' => '一般の申請', 'backoffice_task_type' => null]);
        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'general_card',
            applicantUserId: User::factory()->create()->id,
            title: '既定の処理区分',
            formData: [],
        ));

        $this->assertSame(BackOfficeTaskSettingsSnapshot::DEFAULT_TASK_TYPE, $this->draftedSettings($draft->id)['taskType']);
        $this->assertSame(BackOfficeTaskSettingsSnapshot::DEFAULT_TASK_TYPE, BackOfficeWorkflowTaskSetting::query()->whereKey($draft->id)->value('task_type'));
    }

    /** @return array<string, mixed> 起票イベントの申請時点の設定 */
    private function draftedSettings(string $draftId): array
    {
        $payload = json_decode((string) DB::table('stored_events')
            ->where('event_class', 'workflow_request.drafted')
            ->where('aggregate_uuid', $draftId)
            ->value('event_properties'), true);

        return $payload['backofficeTaskSettings'];
    }

    public function test_the_task_made_at_approval_uses_the_master_values_at_the_time_of_the_draft(): void
    {
        $requestType = $this->makeBusinessCardType();
        $applicant = User::factory()->create();
        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'business_card',
            applicantUserId: $applicant->id,
            title: 'タクシー代',
            formData: ['amount' => 1000],
        ));

        // 起票のあとに、申請種別マスタを変える(名称・処理区分・担当部署)。
        $this->updateRequestType($requestType, ['name' => '変更後の名称', 'backoffice_task_type' => 'other', 'backoffice_department' => '経理部']);

        $approver = $this->createApprover();
        $this->bus()->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $draft->id,
            submittedByUserId: $applicant->id,
            approverUserId: $approver->id,
        ));
        $this->bus()->dispatch(new ApproveWorkflowRequest(workflowRequestId: $draft->id, approvedByUserId: $approver->id));

        $task = BackOfficeTask::query()->where('source_id', $draft->id)->sole();
        $this->assertSame('名刺申請: タクシー代', $task->title);
        $this->assertSame('business_card', $task->task_type);
        $this->assertSame('総務部', $task->assigned_department);
    }

    public function test_the_transition_master_at_the_time_of_the_draft_decides_the_allowed_transitions(): void
    {
        $staff = $this->makeStaff();
        $requestType = $this->makeBusinessCardType(['allowed_status_transitions' => ['not_started' => ['in_review']]]);
        $draftId = $this->draftSubmitAndApprove($requestType);
        $task = BackOfficeTask::query()->where('source_id', $draftId)->sole();

        // 承認のあとにマスタを変えても、申請時点の遷移マスタで判定する。
        $this->updateRequestType($requestType, ['allowed_status_transitions' => ['not_started' => ['payment_scheduled']]]);

        $this->actingAs($staff)->postJson("/api/backoffice-tasks/{$task->id}/status", [
            'status' => 'payment_scheduled',
        ])->assertStatus(422);

        $this->actingAs($staff)->postJson("/api/backoffice-tasks/{$task->id}/status", [
            'status' => 'in_review',
        ])->assertOk()->assertJsonPath('status', 'in_review');
    }

    public function test_a_request_type_without_a_backoffice_task_has_no_settings_row_and_creates_no_task(): void
    {
        $requestType = $this->makeBusinessCardType(['requires_backoffice_task' => false]);
        $draftId = $this->draftSubmitAndApprove($requestType);

        $this->assertFalse(BackOfficeWorkflowTaskSetting::query()->whereKey($draftId)->exists());
        $this->assertFalse(BackOfficeTask::query()->where('source_id', $draftId)->exists());
    }

    public function test_only_the_requires_task_requests_have_a_settings_row(): void
    {
        $withTask = $this->makeBusinessCardType();
        $withoutTask = $this->makeBusinessCardType(['code' => 'no_task', 'name' => '作業なし', 'requires_backoffice_task' => false]);
        $taskDraftId = $this->draftSubmitAndApprove($withTask);
        $noTaskDraftId = $this->draftSubmitAndApprove($withoutTask);

        $this->assertTrue(BackOfficeWorkflowTaskSetting::query()->whereKey($taskDraftId)->exists());
        $this->assertFalse(BackOfficeWorkflowTaskSetting::query()->whereKey($noTaskDraftId)->exists());
        $this->assertSame(1, BackOfficeTask::query()->count());
    }
}
