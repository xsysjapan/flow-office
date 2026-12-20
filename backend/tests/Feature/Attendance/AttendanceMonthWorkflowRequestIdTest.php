<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceMonth;
use App\Models\AttendanceMonthWorkflowLink;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 月次勤怠の応答の workflow_request_id(対応表 attendance_month_workflow_links で stored_event_id が最大の行)。
 * 時刻を固定し、提出→差戻し→再申請が同一秒に起きても最新の申請を指すこと(B2 論点3)。
 */
class AttendanceMonthWorkflowRequestIdTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function submitMonth(User $employee, User $approver, string $yearMonth)
    {
        return $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();
    }

    private function monthWithAttendance(User $employee): string
    {
        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();

        return Carbon::today($employee->timezone)->format('Y-m');
    }

    public function test_the_latest_workflow_request_is_returned_after_return_and_resubmit_within_the_same_second(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 10:00:00', 'UTC'));
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $yearMonth = $this->monthWithAttendance($employee);

        $first = $this->submitMonth($employee, $approver, $yearMonth)->json('workflow_request_id');
        $monthId = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->value('id');
        $this->assertNotNull($first);

        $this->returnRequest('attendance_month', $monthId, $approver)->assertOk();
        $second = $this->submitMonth($employee, $approver, $yearMonth)->json('workflow_request_id');

        $this->assertNotNull($second);
        $this->assertNotSame($first, $second);
        $this->assertSame(2, AttendanceMonthWorkflowLink::query()->where('attendance_month_id', $monthId)->count());
        $this->assertSame(
            1,
            DB::table('stored_events')->whereIn('aggregate_uuid', [$first, $second])->where('event_class', 'workflow_request.drafted')
                ->selectRaw('count(distinct created_at) as c')->value('c'),
            '2回の起票は同一秒(順序は stored_event_id だけで決まる)',
        );
        $this->assertSame($second, $this->actingAs($employee)->getJson("/api/attendance/months/{$yearMonth}")->json('month.workflow_request_id'));
        $this->assertSame($second, $this->workflowRequestIdFor('attendance_month', $monthId));
    }

    public function test_after_return_resubmit_and_approve_the_latest_request_is_the_submitted_one(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $yearMonth = $this->monthWithAttendance($employee);

        $first = $this->submitMonth($employee, $approver, $yearMonth)->json('workflow_request_id');
        $monthId = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->value('id');
        $this->returnRequest('attendance_month', $monthId, $approver)->assertOk();
        $second = $this->submitMonth($employee, $approver, $yearMonth)->json('workflow_request_id');

        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($first)->status);
        $this->assertSame('submitted', WorkflowRequest::query()->findOrFail($second)->status);
        $this->actingAs($approver)->getJson("/api/attendance-months/{$monthId}")
            ->assertJsonPath('status', 'submitted')->assertJsonPath('workflow_request_id', $second);

        $this->approveRequest('attendance_month', $monthId, $approver)->assertOk();

        $this->actingAs($employee)->getJson("/api/attendance/months/{$yearMonth}")
            ->assertJsonPath('month.status', 'approved')->assertJsonPath('month.workflow_request_id', $second);
    }

    public function test_the_list_includes_workflow_request_id_and_a_month_without_a_link_gives_null(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $yearMonth = $this->monthWithAttendance($employee);
        $workflowRequestId = $this->submitMonth($employee, $approver, $yearMonth)->json('workflow_request_id');

        $unlinked = AttendanceMonth::query()->create([
            'user_id' => $employee->id, 'year_month' => '2020-01', 'status' => 'draft',
        ]);

        $queries = function () use ($employee): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->actingAs($employee)->getJson('/api/attendance/months/mine')->assertOk();
            $count = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'attendance_month_workflow_links'))->count();
            DB::disableQueryLog();

            return [$count, collect($response->json('data') ?? $response->json())->pluck('workflow_request_id', 'year_month')->all()];
        };

        [$count, $ids] = $queries();
        $this->assertSame($workflowRequestId, $ids[$yearMonth]);
        $this->assertNull($ids['2020-01']);
        $this->assertSame(1, $count, '対応表への問い合わせは一覧全体で1回');

        AttendanceMonth::query()->create(['user_id' => $employee->id, 'year_month' => '2020-02', 'status' => 'draft']);
        AttendanceMonth::query()->create(['user_id' => $employee->id, 'year_month' => '2020-03', 'status' => 'draft']);
        [$countMore] = $queries();
        $this->assertSame(1, $countMore, '件数が増えても増えない');
        $this->assertNotNull($unlinked->id);
    }
}
