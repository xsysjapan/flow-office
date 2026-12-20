<?php

namespace Tests\Feature\ShiftSwap;

use App\Domain\Attendance\Aggregates\EmployeeCalendarEntryAggregate;
use App\Models\CompanyCalendar;
use App\Models\ShiftSwapWorkflowLink;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 振替休日申請の応答の workflow_request_id(対応表 shift_swap_workflow_links の1行)。
 * 再申請ごとに新しい申請(対象)ができるため、対象とワークフローは1:1(B2 論点2・4)。
 * 対象週は 2026-08-10(月)〜2026-08-16(日)。
 */
class ShiftSwapWorkflowRequestIdTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use RefreshDatabase;

    private function employeeWithWeek(WorkStyle $workStyle): User
    {
        $user = User::factory()->create();
        foreach (['2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14'] as $date) {
            $this->assign($user, $workStyle, $date, 'weekday', true, false, "{$date}T09:00:00+09:00", "{$date}T16:40:00+09:00");
        }
        $this->assign($user, $workStyle, '2026-08-16', 'legal_holiday', false, true, null, null);

        return $user;
    }

    private function workStyle(): WorkStyle
    {
        $calendar = CompanyCalendar::query()->create(['name' => '2026年度-'.Str::random(6), 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);

        return WorkStyle::query()->create([
            'code' => 'fixed-'.Str::random(8), 'name' => '固定勤務', 'work_time_system' => WorkStyle::WORK_TIME_SYSTEM_FIXED,
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
            'legal_holiday_rule' => WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY,
        ]);
    }

    private function assign(User $user, WorkStyle $workStyle, string $date, string $dayType, bool $working, bool $legal, ?string $start, ?string $end): void
    {
        EmployeeCalendarEntryAggregate::retrieve((string) Str::uuid())->assign(
            userId: $user->id, workDate: $date, workStyleId: $workStyle->id, shiftPatternId: null,
            dayType: $dayType, isWorkingDay: $working,
            isLegalHoliday: $legal, isCompanyHoliday: false,
            plannedStartAt: $start, plannedEndAt: $end,
            plannedBreakMinutes: 0, plannedBreakStartAt: null, plannedBreakEndAt: null,
            isPublished: true, isManuallyOverridden: false, assignedByUserId: $user->id,
        )->persist();
    }

    private function request(User $employee, User $approver)
    {
        return $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-12',
            'substitute_date' => '2026-08-16',
            'approver_user_id' => $approver->id,
        ])->assertCreated();
    }

    public function test_each_new_request_has_its_own_workflow_request_id_one_to_one(): void
    {
        $workStyle = $this->workStyle();
        $approver = $this->createApprover();
        $employeeA = $this->employeeWithWeek($workStyle);
        $employeeB = $this->employeeWithWeek($workStyle);

        $a = $this->request($employeeA, $approver);
        $b = $this->request($employeeB, $approver);

        $aRequestId = $a->json('workflow_request_id');
        $bRequestId = $b->json('workflow_request_id');
        $this->assertNotNull($aRequestId);
        $this->assertNotNull($bRequestId);
        $this->assertNotSame($aRequestId, $bRequestId);
        $this->assertSame($a->json('id'), WorkflowRequest::query()->findOrFail($aRequestId)->subject_id);
        $this->assertSame(1, ShiftSwapWorkflowLink::query()->where('shift_swap_request_id', $a->json('id'))->count());
        $this->assertSame($aRequestId, $this->workflowRequestIdFor('shift_swap_request', $a->json('id')));
        $this->assertSame($bRequestId, $this->workflowRequestIdFor('shift_swap', $b->json('id')));

        $this->actingAs($employeeA)->getJson('/api/shift-swap/requests/'.$a->json('id'))
            ->assertJsonPath('workflow_request_id', $aRequestId);

        // 複数件の一覧(自分の申請一覧)でも、対応表への問い合わせは1回(対象ID一括)。同じ社員の1件目を差し戻してから、2件目を申請する。
        $this->returnRequest('shift_swap_request', $a->json('id'), $approver)->assertOk();
        $a2 = $this->request($employeeA, $approver);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $list = $this->actingAs($employeeA)->getJson('/api/shift-swap/requests/mine')->assertOk();
        $linkQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'shift_swap_workflow_links'))->count();
        DB::disableQueryLog();
        $this->assertSame(1, $linkQueries);
        $this->assertEquals(
            [$a->json('id') => $aRequestId, $a2->json('id') => $a2->json('workflow_request_id')],
            collect($list->json('data') ?? $list->json())->pluck('workflow_request_id', 'id')->all(),
        );
    }

    public function test_return_and_a_new_request_give_a_new_one_to_one_pair_and_approve_uses_the_helper(): void
    {
        $workStyle = $this->workStyle();
        $approver = $this->createApprover();
        $employee = $this->employeeWithWeek($workStyle);

        $first = $this->request($employee, $approver);
        $this->returnRequest('shift_swap_request', $first->json('id'), $approver)->assertOk();
        $second = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-12', 'substitute_date' => '2026-08-16', 'approver_user_id' => $approver->id,
            'resubmission_of' => $first->json('workflow_request_id'),
        ])->assertCreated();

        $this->assertNotSame($first->json('id'), $second->json('id'));
        $this->assertNotSame($first->json('workflow_request_id'), $second->json('workflow_request_id'));
        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($first->json('workflow_request_id'))->status);
        $this->assertSame('submitted', WorkflowRequest::query()->findOrFail($second->json('workflow_request_id'))->status);

        $this->approveRequest('shift_swap_request', $second->json('id'), $approver)->assertOk();
        $this->actingAs($employee)->getJson('/api/shift-swap/requests/'.$second->json('id'))
            ->assertJsonPath('status', 'approved')->assertJsonPath('workflow_request_id', $second->json('workflow_request_id'));
    }

    public function test_the_list_includes_workflow_request_id_without_extra_queries_per_request(): void
    {
        $workStyle = $this->workStyle();
        $approver = $this->createApprover();
        $employee = $this->employeeWithWeek($workStyle);
        $first = $this->request($employee, $approver);
        // 1件目を差し戻して別の週(対象日)で再度申請できる状態にはせず、同じ利用者の申請は1件にして件数の増加は別の対象で確かめる。
        $linkQueries = function () use ($employee): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->actingAs($employee)->getJson('/api/shift-swap/requests/mine')->assertOk();
            $count = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'shift_swap_workflow_links'))->count();
            DB::disableQueryLog();

            return [$count, collect($response->json('data') ?? $response->json())->pluck('workflow_request_id', 'id')->all()];
        };

        [$count, $ids] = $linkQueries();
        $this->assertSame([$first->json('id') => $first->json('workflow_request_id')], $ids);
        $this->assertSame(1, $count);

        // 対応の無い申請(再生成前の状態)は null。
        DB::table('shift_swap_workflow_links')->delete();
        [$countAfter, $idsAfter] = $linkQueries();
        $this->assertSame([$first->json('id') => null], $idsAfter);
        $this->assertSame(1, $countAfter);
    }
}
