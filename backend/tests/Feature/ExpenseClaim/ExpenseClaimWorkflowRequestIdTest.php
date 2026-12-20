<?php

namespace Tests\Feature\ExpenseClaim;

use App\Models\ExpenseCategory;
use App\Models\ExpenseClaimWorkflowLink;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 経費精算の応答の workflow_request_id(対応表 expense_claim_workflow_links で stored_event_id が最大の行)。
 * 時刻を固定し、提出→差戻し→再申請が同一秒に起きても最新の申請を指すこと(B2 論点3)。
 */
class ExpenseClaimWorkflowRequestIdTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function category(): ExpenseCategory
    {
        return ExpenseCategory::query()->firstOrCreate(['code' => 'transportation'], [
            'name' => '交通費',
            'evidence_type_default' => ExpenseCategory::EVIDENCE_FACT_REFERENCE_AVAILABLE,
        ]);
    }

    private function draftWithItem(User $employee): string
    {
        $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $this->category()->id, 'amount' => 500,
        ])->assertCreated();

        return $claimId;
    }

    private function submit(User $employee, string $claimId, User $approver)
    {
        return $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertOk();
    }

    public function test_the_latest_workflow_request_is_returned_after_return_and_resubmit_within_the_same_second(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 10:00:00'));
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $claimId = $this->draftWithItem($employee);

        $first = $this->submit($employee, $claimId, $approver)->json('workflow_request_id');
        $this->assertNotNull($first);

        $this->returnRequest('expense_claim', $claimId, $approver)->assertOk();
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $this->category()->id, 'amount' => 300,
        ])->assertCreated();
        $second = $this->submit($employee, $claimId, $approver)->json('workflow_request_id');

        $this->assertNotNull($second);
        $this->assertNotSame($first, $second);
        $this->assertSame(2, ExpenseClaimWorkflowLink::query()->where('claim_id', $claimId)->count());
        $this->assertSame(
            1,
            DB::table('stored_events')->whereIn('aggregate_uuid', [$first, $second])->where('event_class', 'workflow_request.drafted')
                ->selectRaw('count(distinct created_at) as c')->value('c'),
            '2回の起票は同一秒(順序は stored_event_id だけで決まる)',
        );
        $this->assertSame($second, $this->actingAs($employee)->getJson("/api/expense-claims/{$claimId}")->json('workflow_request_id'));
        $this->assertSame($second, $this->workflowRequestIdFor('expense_claim', $claimId));
    }

    public function test_after_return_resubmit_and_approve_the_latest_request_is_the_submitted_one(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $claimId = $this->draftWithItem($employee);

        $first = $this->submit($employee, $claimId, $approver)->json('workflow_request_id');
        $this->returnRequest('expense_claim', $claimId, $approver)->assertOk();
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $this->category()->id, 'amount' => 300,
        ])->assertCreated();
        $second = $this->submit($employee, $claimId, $approver)->json('workflow_request_id');

        $detail = $this->actingAs($approver)->getJson("/api/expense-claims/{$claimId}");
        $detail->assertJsonPath('status', 'in_review')->assertJsonPath('workflow_request_id', $second);
        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($first)->status);
        $this->assertSame('submitted', WorkflowRequest::query()->findOrFail($second)->status);

        $this->approveRequest('expense_claim', $claimId, $approver)->assertOk();

        $this->actingAs($employee)->getJson("/api/expense-claims/{$claimId}")
            ->assertJsonPath('status', 'approved')->assertJsonPath('workflow_request_id', $second);
    }

    public function test_a_null_stored_event_id_row_is_treated_as_the_oldest_and_a_missing_row_gives_null(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $claimId = $this->draftWithItem($employee);

        $this->actingAs($employee)->getJson("/api/expense-claims/{$claimId}")->assertJsonPath('workflow_request_id', null);

        $latest = $this->submit($employee, $claimId, $approver)->json('workflow_request_id');
        // 再生成前の行(stored_event_id が null)が別にあっても、stored_event_id を持つ行が優先される。
        ExpenseClaimWorkflowLink::query()->create([
            'workflow_request_id' => (string) Str::uuid(), 'claim_id' => $claimId, 'stored_event_id' => null,
        ]);

        $this->actingAs($employee)->getJson("/api/expense-claims/{$claimId}")->assertJsonPath('workflow_request_id', $latest);
    }

    public function test_the_list_includes_workflow_request_id_without_extra_queries_per_claim(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $first = $this->draftWithItem($employee);
        $firstRequestId = $this->submit($employee, $first, $approver)->json('workflow_request_id');

        $linkQueries = function () use ($employee): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->actingAs($employee)->getJson('/api/expense-claims/mine')->assertOk();
            $count = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'expense_claim_workflow_links'))->count();
            DB::disableQueryLog();

            return [$count, collect($response->json('data'))->pluck('workflow_request_id', 'id')->all()];
        };

        [$oneClaimQueries, $one] = $linkQueries();
        $this->assertSame([$first => $firstRequestId], $one);

        foreach ([1, 2] as $_) {
            $claimId = $this->draftWithItem($employee);
            $this->submit($employee, $claimId, $approver);
        }
        $draftOnly = $this->draftWithItem($employee);

        [$manyClaimQueries, $many] = $linkQueries();
        $this->assertCount(4, $many);
        $this->assertNull($many[$draftOnly]);
        $this->assertSame($firstRequestId, $many[$first]);
        $this->assertSame($oneClaimQueries, $manyClaimQueries, '件数が増えても対応表への問い合わせは増えない');
        $this->assertSame(1, $manyClaimQueries);
    }
}
