<?php

namespace Tests\Feature\Attendance;

use App\Domain\Attendance\Projectors\AttendanceWorkflowLinkProjector;
use App\Domain\Attendance\Reactors\AttendanceMonthApprovalOnWorkflowRequestApprovedReactor;
use App\Domain\Attendance\Reactors\AttendanceMonthRevertOnConfirmationRevertRequestApprovedReactor;
use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Models\AttendanceConfirmationRevertWorkflowLink;
use App\Models\AttendanceMonth;
use App\Models\AttendanceMonthWorkflowLink;
use App\Models\User;
use App\Models\WorkflowRequest;
use Database\Seeders\RequestTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 勤怠文脈の対応表(attendance_month_workflow_links・attendance_confirmation_revert_workflow_links)の検証。
 *
 * - AttendanceWorkflowLinkProjector: 起票(workflow_request.drafted)から対応表を作る条件と冪等性。
 * - 実際の起票・提出の経路で対応表ができ、event-sourcing:replayで作り直しても同じ行になること。
 * - 対応の無いワークフローの承認では勤怠の Reactor が何もしないこと。
 */
class AttendanceWorkflowLinkTest extends TestCase
{
    use GrantsApprovalPermission;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RequestTypeSeeder::class);
    }

    private function projector(): AttendanceWorkflowLinkProjector
    {
        return app(AttendanceWorkflowLinkProjector::class);
    }

    /**
     * @param  array<string, mixed>  $formData
     */
    private function drafted(string $workflowRequestId, ?string $subjectType, ?string $subjectId, ?string $requestTypeCode = null, array $formData = []): WorkflowRequestDrafted
    {
        return (new WorkflowRequestDrafted(
            requestTypeId: null,
            requestTypeCode: $requestTypeCode,
            applicantUserId: (string) Str::uuid(),
            title: '申請',
            formData: $formData,
            approverUserId: (string) Str::uuid(),
            subjectType: $subjectType,
            subjectId: $subjectId,
        ))->setAggregateRootUuid($workflowRequestId);
    }

    private function submitMonth(User $employee, User $approver): AttendanceMonth
    {
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');

        $this->actingAs($employee)->postJson('/api/attendance/clock-in');
        $this->actingAs($employee)->postJson('/api/attendance/clock-out');
        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();

        return AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->firstOrFail();
    }

    private function draftConfirmationRevert(User $applicant, User $approver, string $yearMonth): string
    {
        $response = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => 'attendance_confirmation_revert',
            'title' => '勤怠確定取消依頼',
            'form_data' => ['target_year_month' => $yearMonth, 'reason' => '打刻の修正が必要なため'],
            'approver_user_id' => $approver->id,
        ]);
        $response->assertCreated();

        return $response->json('id');
    }

    public function test_drafted_attendance_month_creates_its_link_and_other_subjects_do_not(): void
    {
        $workflowRequestId = (string) Str::uuid();
        $monthId = (string) Str::uuid();

        $this->projector()->onWorkflowRequestDrafted($this->drafted($workflowRequestId, 'attendance_month', $monthId));
        $this->projector()->onWorkflowRequestDrafted($this->drafted((string) Str::uuid(), 'expense_claim', (string) Str::uuid()));
        $this->projector()->onWorkflowRequestDrafted($this->drafted((string) Str::uuid(), 'shift_swap_request', (string) Str::uuid()));
        $this->projector()->onWorkflowRequestDrafted($this->drafted((string) Str::uuid(), null, null, 'paid_leave_request'));

        $this->assertDatabaseHas('attendance_month_workflow_links', [
            'workflow_request_id' => $workflowRequestId,
            'attendance_month_id' => $monthId,
        ]);
        $this->assertSame(1, AttendanceMonthWorkflowLink::query()->count());
        $this->assertSame(0, AttendanceConfirmationRevertWorkflowLink::query()->count());
    }

    public function test_confirmation_revert_link_is_created_only_for_the_revert_request_type_without_subject(): void
    {
        $workflowRequestId = (string) Str::uuid();
        $applicantId = (string) Str::uuid();
        $drafted = (new WorkflowRequestDrafted(
            requestTypeId: null,
            requestTypeCode: 'attendance_confirmation_revert',
            applicantUserId: $applicantId,
            title: '勤怠確定取消依頼',
            formData: ['target_year_month' => '2026-07', 'reason' => '理由'],
            approverUserId: (string) Str::uuid(),
        ))->setAggregateRootUuid($workflowRequestId);

        $this->projector()->onWorkflowRequestDrafted($drafted);
        // 別の申請種別(subjectなし)は作らない。subjectを持つ申請(月次勤怠)は、申請種別の値に関係なく月次勤怠の表だけに作る。
        $this->projector()->onWorkflowRequestDrafted($this->drafted((string) Str::uuid(), null, null, 'asset_loan', ['asset_id' => (string) Str::uuid()]));
        $monthWorkflowId = (string) Str::uuid();
        $this->projector()->onWorkflowRequestDrafted($this->drafted($monthWorkflowId, 'attendance_month', (string) Str::uuid(), 'attendance_confirmation_revert'));

        $this->assertDatabaseHas('attendance_confirmation_revert_workflow_links', [
            'workflow_request_id' => $workflowRequestId,
            'applicant_user_id' => $applicantId,
            'target_year_month' => '2026-07',
            'reason' => '理由',
        ]);
        $this->assertSame(1, AttendanceConfirmationRevertWorkflowLink::query()->count());
        $this->assertDatabaseMissing('attendance_confirmation_revert_workflow_links', ['workflow_request_id' => $monthWorkflowId]);
        $this->assertDatabaseHas('attendance_month_workflow_links', ['workflow_request_id' => $monthWorkflowId]);
        $this->assertSame(1, AttendanceMonthWorkflowLink::query()->count());
    }

    public function test_reprocessing_the_same_drafted_event_keeps_one_row(): void
    {
        $workflowRequestId = (string) Str::uuid();
        $drafted = $this->drafted($workflowRequestId, 'attendance_month', (string) Str::uuid());

        $this->projector()->onWorkflowRequestDrafted($drafted);
        $this->projector()->onWorkflowRequestDrafted($drafted);

        $this->assertSame(1, AttendanceMonthWorkflowLink::query()->where('workflow_request_id', $workflowRequestId)->count());
    }

    public function test_submitting_a_month_and_drafting_a_revert_request_create_their_links_and_replay_rebuilds_the_same_rows(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $month = $this->submitMonth($employee, $approver);
        $monthWorkflowId = WorkflowRequest::query()->where('subject_id', $month->id)->value('id');

        $revertWorkflowId = $this->draftConfirmationRevert($employee, $approver, $month->year_month);

        $this->assertDatabaseHas('attendance_month_workflow_links', [
            'workflow_request_id' => $monthWorkflowId,
            'attendance_month_id' => $month->id,
        ]);
        $this->assertDatabaseHas('attendance_confirmation_revert_workflow_links', [
            'workflow_request_id' => $revertWorkflowId,
            'applicant_user_id' => $employee->id,
            'target_year_month' => $month->year_month,
            'reason' => '打刻の修正が必要なため',
        ]);

        $before = $this->linkRows();

        DB::table('attendance_month_workflow_links')->delete();
        DB::table('attendance_confirmation_revert_workflow_links')->delete();
        Artisan::call('event-sourcing:replay', ['projector' => [AttendanceWorkflowLinkProjector::class], '--force' => true]);

        $this->assertSame($before, $this->linkRows());
    }

    public function test_approval_and_revert_reactors_do_nothing_for_a_workflow_without_a_link(): void
    {
        $unknownWorkflowRequestId = (string) Str::uuid();
        $eventsBefore = EloquentStoredEvent::query()->count();

        app(AttendanceMonthApprovalOnWorkflowRequestApprovedReactor::class)
            ->onWorkflowRequestApproved((new WorkflowRequestApproved((string) Str::uuid()))->setAggregateRootUuid($unknownWorkflowRequestId));
        app(AttendanceMonthRevertOnConfirmationRevertRequestApprovedReactor::class)
            ->onWorkflowRequestApproved((new WorkflowRequestApproved((string) Str::uuid()))->setAggregateRootUuid($unknownWorkflowRequestId));

        $this->assertSame($eventsBefore, EloquentStoredEvent::query()->count());
    }

    /**
     * 対応表の行を、作り直しの比較用に(時刻を除いて)並べた配列にする。
     *
     * @return array{month: list<array<string, mixed>>, revert: list<array<string, mixed>>}
     */
    private function linkRows(): array
    {
        return [
            'month' => AttendanceMonthWorkflowLink::query()->orderBy('workflow_request_id')
                ->get(['workflow_request_id', 'attendance_month_id'])->map->getAttributes()->values()->all(),
            'revert' => AttendanceConfirmationRevertWorkflowLink::query()->orderBy('workflow_request_id')
                ->get(['workflow_request_id', 'applicant_user_id', 'target_year_month', 'reason'])->map->getAttributes()->values()->all(),
        ];
    }
}
