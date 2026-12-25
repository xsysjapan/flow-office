<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 業務側の却下の印(isRejection。changeset 20261224-rejection-display-business)が、read-models:rebuild(作り直し)で
 * イベントから同じ値に戻ること。印を持たない旧イベント(印を足す前の差戻し)を作り直すと、差戻し(false)として読まれること。
 * 経費精算で確かめる(有給などの業務は同じ仕組み。単体の読み戻しは ReturnedRejectionFlagLegacyEventTest)。
 */
class RejectionFlagRebuildTest extends TestCase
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

    public function test_a_rebuild_keeps_the_flag_and_an_event_saved_without_it_reads_as_a_return(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 10:00:00', 'UTC'));
        $employee = $this->createEventUser('Flag Employee');
        $approver = $this->createEventAdmin('Flag Approver');
        $category = ExpenseCategory::query()->create([
            'code' => 'transportation', 'name' => '交通費',
            'evidence_type_default' => ExpenseCategory::EVIDENCE_FACT_REFERENCE_AVAILABLE,
        ]);
        $claimId = $this->actingAsEventUser($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAsEventUser($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => 500,
        ])->assertCreated();
        $this->actingAsEventUser($employee)->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $approver->id])->assertOk();
        $workflowId = (string) WorkflowRequest::query()->where('subject_type', 'expense_claim')->where('subject_id', $claimId)->value('id');
        $this->actingAsEventUser($approver)->postJson("/api/workflow-requests/{$workflowId}/reject", ['reason' => '今回は認められません'])->assertOk();

        app(ReadModelRebuilder::class)->rebuild(false);
        $this->assertTrue(ExpenseClaim::query()->findOrFail($claimId)->is_rejection);
        $this->assertContains('rejected', $this->actionsOf($claimId));

        // 印を足す前に保存された差戻し(isRejectionの項目が無い)に書き換えてから作り直す。
        $row = DB::table('stored_events')->where('event_class', 'expense_claim.returned')->where('aggregate_uuid', $claimId)->first();
        $payload = json_decode($row->event_properties, true);
        unset($payload['isRejection']);
        DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);

        app(ReadModelRebuilder::class)->rebuild(false);
        $this->assertFalse(ExpenseClaim::query()->findOrFail($claimId)->is_rejection);
        $this->assertSame(['drafted', 'submitted', 'returned'], array_values(array_intersect(
            $this->actionsOf($claimId),
            ['drafted', 'submitted', 'returned', 'rejected'],
        )));
    }

    /** @return list<string> */
    private function actionsOf(string $claimId): array
    {
        return DB::table('expense_claim_history_entries')->where('expense_claim_id', $claimId)->orderBy('id')->pluck('action')->all();
    }
}
