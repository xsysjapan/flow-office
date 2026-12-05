<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\AttendanceMonth;
use App\Models\AttendanceMonthWorkflowLink;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaimWorkflowLink;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;

/**
 * 経費・月次勤怠の対応表の stored_event_id が、read-models:rebuild(ReadModelRebuilder)で同じ値に再現され、
 * 2回目の作り直しで差分が出ないこと(B2 論点3)。提出→差戻し→再申請の2行ずつ。前提データはAPI(Command)で作る。
 */
class WorkflowLinkStoredEventIdRebuildTest extends TestCase
{
    use ApprovesWorkflowRequests;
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

    /** @return list<array<string, mixed>> */
    private function links(string $modelClass): array
    {
        return $modelClass::query()->orderBy('workflow_request_id')->get()
            ->map(fn ($link) => collect($link->getAttributes())->except(['created_at', 'updated_at'])->all())
            ->values()->all();
    }

    public function test_stored_event_id_of_the_links_is_reproduced_by_a_rebuild(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 10:00:00', 'UTC'));
        $employee = $this->createEventUser('Link Employee');
        $approver = $this->createEventAdmin('Link Approver');

        // 経費: 提出→差戻し→再申請。
        $category = ExpenseCategory::query()->create([
            'code' => 'transportation', 'name' => '交通費',
            'evidence_type_default' => ExpenseCategory::EVIDENCE_FACT_REFERENCE_AVAILABLE,
        ]);
        $claimId = $this->actingAsEventUser($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAsEventUser($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => 500,
        ])->assertCreated();
        $this->actingAsEventUser($employee)->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $approver->id])->assertOk();
        $this->actingAsEventUser($approver);
        $this->returnRequest('expense_claim', $claimId)->assertOk();
        $this->actingAsEventUser($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => 300,
        ])->assertCreated();
        $this->actingAsEventUser($employee)->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $approver->id])->assertOk();

        // 月次勤怠: 提出→差戻し→再申請。
        $this->actingAsEventUser($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAsEventUser($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');
        $this->actingAsEventUser($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $approver->id])->assertSuccessful();
        $monthId = AttendanceMonth::query()->where('user_id', $employee->id)->value('id');
        $this->actingAsEventUser($approver);
        $this->returnRequest('attendance_month', $monthId)->assertOk();
        $this->actingAsEventUser($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $approver->id])->assertSuccessful();

        $expenseBefore = $this->links(ExpenseClaimWorkflowLink::class);
        $monthBefore = $this->links(AttendanceMonthWorkflowLink::class);
        $this->assertCount(2, $expenseBefore);
        $this->assertCount(2, $monthBefore);
        foreach ([...$expenseBefore, ...$monthBefore] as $row) {
            $this->assertNotNull($row['stored_event_id']);
        }

        app(ReadModelRebuilder::class)->rebuild(false);

        $this->assertSame($expenseBefore, $this->links(ExpenseClaimWorkflowLink::class));
        $this->assertSame($monthBefore, $this->links(AttendanceMonthWorkflowLink::class));
        $this->assertSame($this->workflowRequestIdFor('expense_claim', $claimId), collect($expenseBefore)->sortBy('stored_event_id')->last()['workflow_request_id']);

        $summary = app(ReadModelRebuilder::class)->rebuild(false);
        $this->assertSame(0, $summary['changed_tables'], '2回目の作り直しで差分が出ない');
    }
}
