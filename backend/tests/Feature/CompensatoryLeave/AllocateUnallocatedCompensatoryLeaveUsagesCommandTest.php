<?php

namespace Tests\Feature\CompensatoryLeave;

use App\Domain\CompensatoryLeaveAccount\Aggregates\CompensatoryLeaveAccountAggregate;
use App\Models\CompensatoryLeaveGrant;
use App\Models\CompensatoryLeaveUsage;
use App\Models\CompensatoryLeaveUsageAllocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 運用コマンド `compensatory-leave:allocate-unallocated-usages`(仕様 決定6・7。データ補正の手順)の検証。
 *
 * 旧データ(本変更の前に取られた同月の代休)の状態は、付与が確定したのに未充当が残っている口座。通常の操作では
 * 再計画のReactorが充当するため、付与の確定(GrantConfirmed)だけを`stored_events`へ直接挿入して作る
 * (`data-correction`の旧データの作り方。ReadModelは作らない)。
 */
class AllocateUnallocatedCompensatoryLeaveUsagesCommandTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    private function reallocationEventCount(): int
    {
        return DB::table('stored_events')->where('event_class', 'compensatory_leave_account.unallocated_usage_allocated')->count();
    }

    /** 休日出勤の付与を下書きのまま、同じ月の代休を申請・承認して未充当を作る。 */
    private function unallocatedUsageWithDraftGrant(User $employee, User $approver): string
    {
        $this->enableCompensatoryLeave();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryHolidayShift($employee, $workStyle, '2026-08-08');
        $this->recordCompensatoryAttendance($employee, '2026-08-08', '09:00', '17:00', [
            ['start' => '2026-08-08T12:00:00+09:00', 'end' => '2026-08-08T13:00:00+09:00'],
        ]);

        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();

        return $requestId;
    }

    /** 付与の確定を、再計画のReactorを経ずに`stored_events`へ直接挿入する(旧データの状態を作る)。 */
    private function insertLegacyGrantConfirmed(User $employee, CompensatoryLeaveGrant $grant): void
    {
        $streamId = CompensatoryLeaveAccountAggregate::streamIdFor($employee->id);
        $version = (int) DB::table('stored_events')->where('aggregate_uuid', $streamId)->max('aggregate_version') + 1;

        DB::table('stored_events')->insert([
            'aggregate_uuid' => $streamId,
            'aggregate_version' => $version,
            'event_version' => 1,
            'event_class' => 'compensatory_leave_account.grant_confirmed',
            'event_properties' => json_encode([
                'userId' => $employee->id,
                'grantId' => $grant->id,
                'confirmedAt' => '2026-08-31 18:00:00',
                'expiresOn' => null,
            ], JSON_THROW_ON_ERROR),
            'meta_data' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function test_the_command_is_a_dry_run_by_default_and_changes_nothing(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $requestId = $this->unallocatedUsageWithDraftGrant($employee, $approver);

        // 付与が確定していない間は、試し実行でも対象は0(充当先が無い)。
        $this->artisan('compensatory-leave:allocate-unallocated-usages')
            ->expectsOutputToContain('0 口座・0 件の消化が対象です')
            ->assertSuccessful();
        $this->assertSame(0, $this->reallocationEventCount());

        $grant = CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail();
        $this->insertLegacyGrantConfirmed($employee, $grant);

        // 確定済みの付与へ充当できる状態になった。既定は試し実行で、何も記録・更新しない。
        $this->artisan('compensatory-leave:allocate-unallocated-usages')
            ->expectsOutputToContain('1 口座・1 件の消化が対象です(試し実行のため未変更)。')
            ->assertSuccessful();

        $this->assertSame(0, $this->reallocationEventCount());
        $this->assertEqualsWithDelta(1.0, (float) CompensatoryLeaveUsage::query()->where('compensatory_leave_request_id', $requestId)->value('unallocated_days'), 0.0001);
        $this->assertSame(0, CompensatoryLeaveUsageAllocation::query()->count());
    }

    public function test_execute_reallocates_once_and_a_second_run_changes_nothing(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $requestId = $this->unallocatedUsageWithDraftGrant($employee, $approver);
        $grant = CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail();
        $this->insertLegacyGrantConfirmed($employee, $grant);

        $this->artisan('compensatory-leave:allocate-unallocated-usages', ['--execute' => true])
            ->expectsOutputToContain('1 口座・1 件の消化を再計画しました。')
            ->assertSuccessful();

        $this->assertSame(1, $this->reallocationEventCount());
        $usage = CompensatoryLeaveUsage::query()->where('compensatory_leave_request_id', $requestId)->firstOrFail();
        $this->assertEqualsWithDelta(0.0, (float) $usage->unallocated_days, 0.0001);
        $this->assertSame($grant->id, $usage->compensatory_leave_grant_id);
        $this->assertEqualsWithDelta(1.0, (float) CompensatoryLeaveUsageAllocation::query()->where('usage_id', $usage->usage_id)->sum('allocated_days'), 0.0001);

        // 2回目は未充当が0のため対象が無く、何も記録しない(冪等)。
        $this->artisan('compensatory-leave:allocate-unallocated-usages', ['--execute' => true])
            ->expectsOutputToContain('0 口座・0 件の消化を再計画しました。')
            ->assertSuccessful();

        $this->assertSame(1, $this->reallocationEventCount());
    }
}
