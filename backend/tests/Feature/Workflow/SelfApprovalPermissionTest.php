<?php

namespace Tests\Feature\Workflow;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Models\AttendanceMonth;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\CreatesRequestTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 自己承認(承認者に申請者本人を指定した提出)は承認の権限(approval.execute。承認ルートと同じ
 * global・approval_task)があるときだけ。権限がなければ提出の前に承認者欄の422で拒否し、何も記録しない。
 */
class SelfApprovalPermissionTest extends TestCase
{
    use CreatesRequestTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    private function draft(User $applicant, ?User $approver): string
    {
        $this->createRequestTypeIfMissing(['code' => 'general_request'] + [
            'name' => '一般申請', 'form_schema' => [], 'requires_backoffice_task' => false, 'is_active' => true,
        ]);

        return app(CommandBus::class)->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'general_request', applicantUserId: $applicant->id, title: '申請', formData: [],
            approverUserId: $approver?->id,
        ))->id;
    }

    private function submit(string $id, User $by, ?User $approver = null): WorkflowRequest
    {
        return app(CommandBus::class)->dispatch(new SubmitWorkflowRequest($id, $by->id, $approver?->id));
    }

    private function eventCount(string $id): int
    {
        return DB::table('stored_events')->where('aggregate_uuid', $id)->count();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function permittedScopes(): array
    {
        return ['global' => ['global'], 'approval_task' => ['approval_task']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('permittedScopes')]
    public function test_self_approval_is_approved_on_submission_when_the_submitter_has_the_permission(string $scope): void
    {
        $applicant = User::factory()->create();
        $this->grantApprovalPermission($applicant, $scope);
        $id = $this->draft($applicant, $applicant);

        $this->assertSame('approved', $this->submit($id, $applicant)->status);
    }

    public function test_self_approval_without_the_permission_is_rejected_before_any_event_is_recorded(): void
    {
        $applicant = User::factory()->create();
        $id = $this->draft($applicant, $applicant);
        $before = $this->eventCount($id);

        try {
            $this->submit($id, $applicant);
            $this->fail('ValidationException expected');
        } catch (ValidationException $e) {
            $this->assertSame(
                ['自分自身を承認者にするには、承認を実行する権限が必要です。'],
                $e->errors()['approver_user_id'],
            );
        }

        $this->assertSame($before, $this->eventCount($id));
        $this->assertSame('draft', WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_group_or_self_scope_only_is_not_an_approval_permission(): void
    {
        foreach (['group', 'self'] as $scope) {
            $applicant = User::factory()->create();
            $this->grantApprovalPermission($applicant, $scope);
            $id = $this->draft($applicant, $applicant);

            try {
                $this->submit($id, $applicant);
                $this->fail("{$scope}: ValidationException expected");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('approver_user_id', $e->errors());
            }
        }
    }

    public function test_naming_another_user_as_approver_stays_pending_even_without_the_permission(): void
    {
        $applicant = User::factory()->create();
        $other = User::factory()->create();
        $id = $this->draft($applicant, $other);

        $this->assertSame('submitted', $this->submit($id, $applicant)->status);
    }

    public function test_via_reactor_the_initiating_user_is_judged(): void
    {
        $applicant = User::factory()->create();
        $id = $this->draft($applicant, $applicant);

        try {
            app(CommandBus::class)->dispatch(new SubmitWorkflowRequest($id, $applicant->id, $applicant->id, true, $applicant->id));
            $this->fail('ValidationException expected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approver_user_id', $e->errors());
        }

        $this->grantApprovalPermission($applicant, 'approval_task');
        $this->assertSame('approved', app(CommandBus::class)->dispatch(
            new SubmitWorkflowRequest($id, $applicant->id, $applicant->id, true, $applicant->id),
        )->status);
    }

    public function test_a_draft_saved_with_a_self_approver_is_rejected_at_submission_when_the_permission_is_missing(): void
    {
        $applicant = User::factory()->create();
        $id = $this->draft($applicant, $applicant);

        $this->actingAs($applicant);
        $this->revokeApprovalBaseline($applicant);
        $this->postJson("/api/workflow-requests/{$id}/submit")
            ->assertStatus(422)->assertJsonValidationErrors(['approver_user_id']);
        $this->assertSame('draft', WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_monthly_submission_with_self_approver_is_rejected_without_the_permission_and_leaves_nothing(): void
    {
        $employee = User::factory()->create();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');
        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $this->revokeApprovalBaseline($employee);
        $workflowCount = WorkflowRequest::query()->count();

        $this->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $employee->id])
            ->assertStatus(422)->assertJsonValidationErrors(['approver_user_id']);

        $this->assertNull(AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->first());
        $this->assertSame($workflowCount, WorkflowRequest::query()->count());

        $this->grantApprovalPermission($employee, 'global');
        $this->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $employee->id])
            ->assertSuccessful()->assertJsonPath('status', 'approved');
    }
}
