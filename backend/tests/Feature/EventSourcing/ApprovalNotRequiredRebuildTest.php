<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\AttendanceMonth;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\SystemSetting;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 承認不要の提出(承認者null。変更セット20261205-approval-requirement-in-handlers)と、承認者ありの提出の両方を含む
 * 履歴を、read-models:rebuild(ReadModelRebuilder)で作り直しても同じ状態に戻り、2回目は差分が出ないこと。
 * 前提データはAPI(Command)で作る。
 */
class ApprovalNotRequiredRebuildTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRebuildHeartbeat();
        config(['read_model_rebuild.claim_wait_seconds' => 0]);
        $this->seedAccessControl();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    public function test_null_approver_and_old_style_submissions_are_reproduced_by_a_rebuild(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 10:00:00', 'UTC'));
        $employee = $this->createEventUser('Rebuild Employee');
        $approver = $this->createEventAdmin('Rebuild Approver');
        $category = ExpenseCategory::query()->create([
            'code' => 'transportation', 'name' => '交通費',
            'evidence_type_default' => ExpenseCategory::EVIDENCE_FACT_REFERENCE_AVAILABLE,
        ]);
        $claim = function (int $amount) use ($employee, $category): string {
            $id = $this->actingAsEventUser($employee)->postJson('/api/expense-claims')->json('id');
            $this->actingAsEventUser($employee)->postJson("/api/expense-claims/{$id}/items", ['category_id' => $category->id, 'amount' => $amount])->assertCreated();

            return $id;
        };

        // 承認不要(承認者null)の経費。
        SystemSetting::current()->update(['expense_claim_requires_approval' => false, 'attendance_requires_approval' => false]);
        $nullClaim = $claim(500);
        $this->actingAsEventUser($employee)->postJson("/api/expense-claims/{$nullClaim}/submit")->assertOk();

        // 承認不要(承認者null)の月次勤怠。
        $this->actingAsEventUser($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAsEventUser($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');
        $this->actingAsEventUser($employee)->postJson("/api/attendance/months/{$yearMonth}/submit")->assertSuccessful();

        // 承認要(承認者あり)の経費。
        SystemSetting::current()->update(['expense_claim_requires_approval' => true]);
        $pendingClaim = $claim(700);
        $this->actingAsEventUser($employee)->postJson("/api/expense-claims/{$pendingClaim}/submit", ['approver_user_id' => $approver->id])->assertOk();

        $snapshot = fn () => [
            'claims' => ExpenseClaim::query()->orderBy('id')->get(['id', 'status', 'approver_user_id'])->toArray(),
            'months' => AttendanceMonth::query()->orderBy('id')->get(['id', 'status', 'approver_user_id'])->toArray(),
            'workflows' => WorkflowRequest::query()->orderBy('id')->get(['id', 'status', 'approver_user_id'])->toArray(),
        ];
        $before = $snapshot();
        $this->assertNull(ExpenseClaim::query()->findOrFail($nullClaim)->approver_user_id);
        $this->assertSame($approver->id, ExpenseClaim::query()->findOrFail($pendingClaim)->approver_user_id);

        app(ReadModelRebuilder::class)->rebuild(false);

        $this->assertSame($before, $snapshot());

        $summary = app(ReadModelRebuilder::class)->rebuild(false);
        $this->assertSame(0, $summary['changed_tables'], '2回目の作り直しで差分が出ない');
    }
}
