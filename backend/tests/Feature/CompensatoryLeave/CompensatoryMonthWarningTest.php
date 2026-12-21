<?php

namespace Tests\Feature\CompensatoryLeave;

use App\Models\AttendanceDay;
use App\Models\CompensatoryGrantDayView;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 月次勤怠の代休警告(`compensatory_leave_warnings`)。
 * 休日出勤の実績が残っている付与を使った代休は整合性の警告を出さない(DBの日付表現に依存しない比較)。
 * 休日出勤の実績が休日でなくなった(取り消された)付与を使っていた月は警告を出す。
 * 状態はAPI(勤怠・代休の申請・承認)経由で作り、ReadModelへ直接書かない。
 */
class CompensatoryMonthWarningTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use RefreshDatabase;

    /** 2026-08の月次勤怠の代休警告(APIの応答)。 */
    private function warningsOf(User $employee): array
    {
        return $this->actingAs($employee)
            ->getJson('/api/attendance/months/2026-08')
            ->assertOk()
            ->json('month.compensatory_leave_warnings');
    }

    public function test_used_holiday_work_grant_whose_work_day_still_exists_raises_no_warning(): void
    {
        $employee = User::factory()->create();
        $this->holidayWorkGrantedAndConfirmed($employee);
        $approver = $this->createApprover();

        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-09-10');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();

        // 前提: 休日出勤の付与が使用済みになっている(この前提が無いと警告は元から出ない)。
        $this->assertSame(
            1,
            CompensatoryGrantDayView::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-08-08')->where('used_days', '>', 0)->count(),
        );
        // 前提: 休日出勤の実績は残っている(休日区分のまま)。
        $this->assertNotNull(AttendanceDay::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-08-08')->first());

        // 期待値の根拠: 休日出勤の実績が残っていれば取り消しではないため、警告は出ない(§1.2)。
        $this->assertSame([], $this->warningsOf($employee));
    }
}
