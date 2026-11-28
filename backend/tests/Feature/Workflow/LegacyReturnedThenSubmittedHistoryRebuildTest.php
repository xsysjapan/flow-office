<?php

namespace Tests\Feature\Workflow;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\PaidLeaveRequest;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestHistoryEntry;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 過去の「差戻し→同じワークフローで再提出」の履歴(差戻しを最終にする前の並び)を、stored_eventsへ直接入れて
 * ReadModelを作り直しても、今までと同じ状態になること(changeset 20261128-returned-is-final、原則2)。
 * 旧イベント(`workflow_request.submitted`が差戻しの後に続く・`paid_leave_request.resubmitted`)はapply・Projectorで読み続ける。
 */
class LegacyReturnedThenSubmittedHistoryRebuildTest extends TestCase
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
        $this->seedAccessControl();
    }

    protected function tearDown(): void
    {
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    public function test_an_old_returned_then_resubmitted_history_rebuilds_to_the_same_state(): void
    {
        $employee = $this->createEventUser('Employee L');
        $approver = $this->createEventUser('Approver L');
        $workflowId = (string) Str::uuid();
        $requestId = (string) Str::uuid();

        // 旧い並び: 申請 → 差戻し → 同じワークフローで再提出 → 承認(drafted に resubmissionOf は無い)。
        $this->append($workflowId, 1, 'workflow_request.drafted', [
            'requestTypeId' => null, 'requestTypeCode' => null, 'applicantUserId' => $employee->id,
            'title' => '2026-08-10 の有給申請', 'formData' => [], 'approverUserId' => $approver->id,
            'subjectType' => 'paid_leave_request', 'subjectId' => $requestId,
        ]);
        $this->append($workflowId, 2, 'workflow_request.submitted', ['approverUserId' => $approver->id, 'submittedByUserId' => $employee->id]);
        $this->append($workflowId, 3, 'workflow_request.returned', ['returnedByUserId' => $approver->id, 'comment' => '日程を確認']);
        $this->append($workflowId, 4, 'workflow_request.submitted', ['approverUserId' => $approver->id, 'submittedByUserId' => $employee->id]);
        $this->append($workflowId, 5, 'workflow_request.approved', ['approvedByUserId' => $approver->id]);

        $this->append($requestId, 1, 'paid_leave_request.requested', [
            'userId' => $employee->id, 'targetDate' => '2026-08-10', 'leaveType' => 'full', 'hours' => null, 'requestedDays' => 1.0,
            'approverUserId' => $approver->id, 'reason' => '私用', 'requestGroupId' => null, 'workflowRequestId' => $workflowId,
        ]);
        $this->append($requestId, 2, 'paid_leave_request.returned', ['returnedByUserId' => $approver->id, 'comment' => '日程を確認', 'userId' => $employee->id]);
        $this->append($requestId, 3, 'paid_leave_request.resubmitted', [
            'resubmittedByUserId' => $employee->id, 'userId' => $employee->id, 'targetDate' => '2026-08-10', 'leaveType' => 'full',
            'hours' => null, 'requestedDays' => 1.0, 'approverUserId' => $approver->id, 'reason' => '私用',
            'requestGroupId' => null, 'workflowRequestId' => $workflowId,
        ]);
        $this->append($requestId, 4, 'paid_leave_request.approved', ['approvedByUserId' => $approver->id, 'userId' => $employee->id]);

        (new ReadModelRebuilder)->rebuild(false);

        $workflow = WorkflowRequest::query()->findOrFail($workflowId);
        $this->assertSame('approved', $workflow->status);
        $this->assertNull($workflow->resubmission_of);
        $this->assertNotNull($workflow->returned_at);
        $this->assertSame(
            ['drafted', 'submitted', 'returned', 'submitted', 'approved'],
            WorkflowRequestHistoryEntry::query()->where('workflow_request_id', $workflowId)->orderBy('stored_event_id')->pluck('action')->all(),
        );
        $this->assertSame('approved', PaidLeaveRequest::query()->findOrFail($requestId)->status);

        // 差戻しの途中で止まっている旧い履歴も、作り直しで差戻しのまま(取消・提出できる状態にしない)。
        $stuckId = (string) Str::uuid();
        $this->append($stuckId, 1, 'workflow_request.drafted', [
            'requestTypeId' => null, 'requestTypeCode' => null, 'applicantUserId' => $employee->id, 'title' => 'x',
            'formData' => [], 'approverUserId' => $approver->id, 'subjectType' => null, 'subjectId' => null,
        ]);
        $this->append($stuckId, 2, 'workflow_request.submitted', ['approverUserId' => $approver->id, 'submittedByUserId' => $employee->id]);
        $this->append($stuckId, 3, 'workflow_request.returned', ['returnedByUserId' => $approver->id, 'comment' => 'c']);

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($stuckId)->status);
        $this->assertSame('approved', WorkflowRequest::query()->findOrFail($workflowId)->status);
    }

    /** @param array<string, mixed> $properties */
    private function append(string $aggregateUuid, int $version, string $eventClass, array $properties): void
    {
        $stored = EloquentStoredEvent::create([
            'aggregate_uuid' => $aggregateUuid,
            'aggregate_version' => $version,
            'event_version' => 1,
            'event_class' => $eventClass,
            'event_properties' => $properties,
            'meta_data' => ['aggregate-root-uuid' => $aggregateUuid, 'created-at' => now()->toDateTimeString(), 'aggregate-root-version' => $version],
            'created_at' => now(),
        ]);
        // 通常の保存と同じく、メタデータに保存したイベントのIDを持たせる(履歴のProjectorが使う)。
        $stored->update(['meta_data' => [...$stored->meta_data->toArray(), 'stored-event-id' => $stored->id]]);
    }
}
