<?php

namespace Tests\Feature\Workflow;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Models\AttendanceMonth;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Support\CreatesRequestTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 提出共通Handler(SubmitWorkflowRequestHandler)の承認者の権限検査。他者を承認者に指定した提出は、
 * 承認者が承認を実行する権限(approval.execute。承認ルートと同じ global・approval_task)を持つときだけ通る。
 * 持たなければ提出の前に承認者欄の422で拒否し、何も記録しない。月次勤怠・有給・汎用申請の代表3経路で確かめる。
 */
class ApproverPermissionTest extends TestCase
{
    use CompensatoryLeaveTestHelpers;
    use CreatesRequestTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    private const PAID_DATE = '2026-08-10';

    /** @return array<string, array{0: string}> */
    public static function routes(): array
    {
        return ['月次勤怠' => ['monthly'], '有給' => ['paid'], '汎用申請' => ['general']];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function routesWithApprovalScope(): array
    {
        $cases = [];
        foreach (['monthly', 'paid', 'general'] as $route) {
            foreach (['global', 'approval_task'] as $scope) {
                $cases["{$route} / {$scope}"] = [$route, $scope];
            }
        }

        return $cases;
    }

    #[DataProvider('routesWithApprovalScope')]
    public function test_an_approver_with_the_permission_in_the_approval_route_scope_is_accepted(string $route, string $scope): void
    {
        $applicant = User::factory()->create();
        $approver = $this->userWithPermission($scope);
        $this->prepareRoute($route, $applicant);
        $id = $route === 'general' ? $this->draftWith($route, $applicant, $approver->id) : null;

        $this->submitWith($route, $applicant, $approver->id, $id)->assertSuccessful();

        $workflow = WorkflowRequest::query()->where('applicant_user_id', $applicant->id)->firstOrFail();
        $this->assertSame('submitted', $workflow->status);
        $this->assertSame($approver->id, $workflow->approver_user_id);
    }

    #[DataProvider('routes')]
    public function test_an_approver_without_the_permission_is_rejected_at_submission_and_nothing_is_recorded(string $route): void
    {
        $applicant = User::factory()->create();
        $approver = User::factory()->create();
        $this->prepareRoute($route, $applicant);
        $id = $route === 'general' ? $this->draftWith($route, $applicant, $approver->id) : null;
        $before = $this->eventCount();

        $this->submitWith($route, $applicant, $approver->id, $id)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['approver_user_id']);

        $this->assertSame($before, $this->eventCount());
        if ($route === 'monthly') {
            $this->assertNull(AttendanceMonth::query()->where('user_id', $applicant->id)->first());
        }
        if ($route === 'general') {
            $this->assertSame('draft', WorkflowRequest::query()->findOrFail($id)->status);
        } else {
            // 有給の入口は下書きの作成と提出を1回で行うため、拒否されると下書きも残らない。
            $this->assertSame(0, WorkflowRequest::query()->count());
        }
    }

    public function test_a_resubmission_whose_approver_lost_the_permission_is_rejected_at_submission(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->userWithPermission('global');
        $this->prepareRoute('general', $applicant);
        $originId = $this->draftWith('general', $applicant, $approver->id);
        $this->submitWith('general', $applicant, null, $originId)->assertSuccessful();
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$originId}/return", ['comment' => '修正してください'])->assertOk();

        $resubmissionId = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => 'general_request', 'title' => '申請し直し', 'form_data' => [],
            'approver_user_id' => $approver->id, 'resubmission_of' => $originId,
        ])->assertCreated()->json('id');
        $this->revokeAllRoles($approver);
        $before = $this->eventCount();

        $this->submitWith('general', $applicant, null, $resubmissionId)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['approver_user_id']);

        $this->assertSame($before, $this->eventCount());
        $this->assertSame('draft', WorkflowRequest::query()->findOrFail($resubmissionId)->status);
    }

    public function test_a_draft_whose_kept_approver_lost_the_permission_is_rejected_when_submitted(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->userWithPermission('global');
        $this->prepareRoute('general', $applicant);
        $id = $this->draftWith('general', $applicant, $approver->id);
        $this->revokeAllRoles($approver);

        // 提出では承認者を指定しない(下書きに保持された承認者を使う)。
        $this->submitWith('general', $applicant, null, $id)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['approver_user_id']);
        $this->assertSame('draft', WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_an_approver_id_that_does_not_exist_is_rejected_with_a_422_on_the_approver_field(): void
    {
        $applicant = User::factory()->create();
        $this->prepareRoute('general', $applicant);
        $missingId = (string) Str::uuid();

        // 存在しない社員の承認者は下書きの入力検証で422になり、申請は作られない。
        $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => 'general_request', 'title' => '申請', 'form_data' => [], 'approver_user_id' => $missingId,
        ])->assertStatus(422)->assertJsonValidationErrors(['approver_user_id']);

        $this->assertSame(0, WorkflowRequest::query()->count());
    }

    public function test_a_permitted_applicant_who_names_self_is_still_approved_on_submission(): void
    {
        $applicant = User::factory()->create();
        $this->grantApprovalPermission($applicant, 'global');
        $this->prepareRoute('general', $applicant);
        $id = $this->draftWith('general', $applicant, $applicant->id);

        $this->submitWith('general', $applicant, null, $id)
            ->assertSuccessful()
            ->assertJsonPath('status', 'approved');
    }

    public function test_the_automatic_approval_without_approval_is_not_checked_for_a_user_without_the_permission(): void
    {
        $applicant = User::factory()->create();
        $this->prepareRoute('monthly', $applicant);
        SystemSetting::current()->update(['attendance_requires_approval' => false]);
        $this->actingAs($applicant);
        $this->revokeApprovalBaseline($applicant);

        // 承認不要の設定では承認者を指定しない(申請者本人の自動承認)。承認権限が無くても通る。
        $this->postJson('/api/attendance/months/'.Carbon::today($applicant->timezone)->format('Y-m').'/submit')
            ->assertSuccessful();

        $this->assertSame('approved', WorkflowRequest::query()->where('applicant_user_id', $applicant->id)->firstOrFail()->status);
    }

    public function test_the_check_agrees_with_the_approver_candidate_search(): void
    {
        $applicant = User::factory()->create();
        $this->prepareRoute('general', $applicant);
        $users = [
            'global' => $this->userWithPermission('global'),
            'approval_task' => $this->userWithPermission('approval_task'),
            'group' => $this->userWithPermission('group'),
            'self' => $this->userWithPermission('self'),
            'none' => User::factory()->create(),
        ];
        $resolver = app(EffectiveAccessResolver::class);
        $candidates = $resolver->userIdsWithPermissionInAnyScope('approval.execute')->all();

        foreach ($users as $label => $user) {
            $permitted = in_array($label, ['global', 'approval_task'], true);
            $this->assertSame($permitted, $resolver->hasPermissionInAnyScope($user, 'approval.execute'), "{$label}: 判定");
            $this->assertSame($permitted, in_array($user->id, $candidates, true), "{$label}: 候補検索");

            $id = $this->draftWith('general', $applicant, $user->id);
            $response = $this->submitWith('general', $applicant, null, $id);
            if ($permitted) {
                $response->assertSuccessful();
            } else {
                $response->assertStatus(422)->assertJsonValidationErrors(['approver_user_id']);
            }
        }
    }

    private function userWithPermission(string $scope): User
    {
        $user = User::factory()->create();
        $this->grantApprovalPermission($user, $scope);

        return $user;
    }

    /** 承認者の権限(割当)を全て外す。提出の時点で権限を失っていた状態を作る。 */
    private function revokeAllRoles(User $user): void
    {
        DB::table('role_assignments')->where('subject_type', 'user')->where('subject_id', $user->id)->delete();
    }

    private function eventCount(): int
    {
        return DB::table('stored_events')->count();
    }

    /** 経路ごとに、申請に必要な準備(勤務予定・残数・申請種別・勤怠)を作る。 */
    private function prepareRoute(string $route, User $employee): void
    {
        if ($route === 'monthly') {
            SystemSetting::current()->update(['attendance_requires_approval' => true]);
            $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
            $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        }

        if ($route === 'paid') {
            SystemSetting::current()->update(['paid_leave_requires_approval' => true]);
            $this->makeCompensatoryWorkingDayShift($employee, $this->approvalWorkStyle(), self::PAID_DATE);
            app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));
        }

        if ($route === 'general') {
            $this->createRequestTypeIfMissing([
                'code' => 'general_request', 'name' => '一般申請', 'form_schema' => [],
                'requires_backoffice_task' => false, 'is_active' => true,
            ]);
        }
    }

    /** 汎用申請の下書きを作る(提出は別の操作)。 */
    private function draftWith(string $route, User $applicant, string $approverId): string
    {
        return $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => 'general_request', 'title' => '申請', 'form_data' => [], 'approver_user_id' => $approverId,
        ])->assertCreated()->json('id');
    }

    /** 提出の操作。月次勤怠は承認者を指定して提出し、有給は入口から提出し、汎用申請は下書きを提出する。 */
    private function submitWith(string $route, User $applicant, ?string $approverId, ?string $workflowId): TestResponse
    {
        if ($route === 'monthly') {
            return $this->actingAs($applicant)->postJson(
                '/api/attendance/months/'.Carbon::today($applicant->timezone)->format('Y-m').'/submit',
                ['approver_user_id' => $approverId],
            );
        }

        if ($route === 'paid') {
            // 有給の入口は下書きを作って提出まで行う(PaidLeaveRequestOnWorkflowRequestReactor)。
            return $this->actingAs($applicant)->postJson('/api/paid-leave/requests/workflow', [
                'target_date' => self::PAID_DATE, 'leave_type' => 'full', 'reason' => '私用', 'approver_user_id' => $approverId,
            ]);
        }

        return $this->actingAs($applicant)->postJson("/api/workflow-requests/{$workflowId}/submit");
    }

    private function approvalWorkStyle(): WorkStyle
    {
        return $this->makeCompensatoryWorkStyle();
    }
}
