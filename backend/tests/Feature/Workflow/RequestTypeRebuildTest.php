<?php

namespace Tests\Feature\Workflow;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\UpdateRequestType;
use App\Domain\Workflow\Support\RequestTypeIds;
use App\Models\RequestType;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\CreatesRequestTypes;
use Tests\TestCase;

/**
 * 申請種別(request_types)は、ReadModelを空にして再生(作り直し)しても同じ内容になること(2回目は変更のあるテーブルが0件)。
 * あわせて、作成イベントの無い request_types の行がある間は作り直しを拒否する保護の検査(移行の実行の記録の後に削除する)を確かめる。
 * 実際に全テーブルを空にして再生するので DatabaseMigrations を使う(SpecialLeaveTypeRebuildTest と同じ形)。
 */
class RequestTypeRebuildTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use CreatesRequestTypes;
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
        Carbon::setTestNow();
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function typeSnapshot(): array
    {
        return RequestType::query()->orderBy('code')->get()->map(fn (RequestType $type) => [
            ...$type->only(['id', 'code', 'name', 'description', 'form_schema', 'requires_attachment', 'attachment_max_size_kb',
                'attachment_allowed_extensions', 'eligible_role_codes', 'requires_backoffice_task', 'backoffice_task_type',
                'backoffice_department', 'allowed_status_transitions', 'is_active']),
            'created_at' => (string) $type->created_at,
            'updated_at' => (string) $type->updated_at,
        ])->all();
    }

    public function test_the_request_types_are_the_same_after_a_rebuild_and_the_second_rebuild_changes_nothing(): void
    {
        $bus = app(CommandBus::class);
        Carbon::setTestNow('2026-12-01 09:00:00');
        $card = $this->createRequestType([
            'code' => 'business_card', 'name' => '名刺申請', 'form_schema' => [['key' => 'quantity', 'type' => 'number']],
            'requires_backoffice_task' => true, 'backoffice_task_type' => 'business_card', 'backoffice_department' => '総務部',
            'allowed_status_transitions' => ['not_started' => ['in_review']], 'eligible_role_codes' => ['employee'],
        ]);
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->createRequestType(['code' => 'general_request', 'name' => '一般申請', 'requires_attachment' => true, 'attachment_max_size_kb' => 512, 'attachment_allowed_extensions' => ['pdf']]);
        Carbon::setTestNow('2026-12-03 11:00:00');
        $bus->dispatch(new UpdateRequestType((string) $card->id, ['name' => '名刺申請(改)', 'isActive' => false, 'description' => '説明']));

        $applicant = $this->createEventUser('Applicant');
        Carbon::setTestNow('2026-12-04 12:00:00');
        $drafted = $bus->dispatch(new DraftWorkflowRequest('general_request', $applicant->id, '一般', ['detail' => 'x'], null));
        Carbon::setTestNow();

        $typesBefore = $this->typeSnapshot();
        $this->assertCount(2, $typesBefore);
        $requestTypeIdBefore = WorkflowRequest::query()->findOrFail($drafted->id)->request_type_id;
        $this->assertSame(RequestTypeIds::uuid('general_request'), $requestTypeIdBefore);

        $first = (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($typesBefore, $this->typeSnapshot(), '作り直しで request_types が再現される(作成日時はイベントの発生時刻のまま)');
        $this->assertSame($requestTypeIdBefore, WorkflowRequest::query()->findOrFail($drafted->id)->request_type_id);
        $changed = array_column(array_filter($first['tables'], fn (array $row) => $row['changed']), 'table');
        $this->assertNotContains('request_types', $changed);
        $this->assertNotContains('workflow_requests', $changed);

        $second = (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame(0, $second['changed_tables'], '2回目の作り直しは変更のあるテーブルが0件');
        $this->assertSame($typesBefore, $this->typeSnapshot());
    }

    public function test_the_types_table_is_listed_as_a_rebuild_target(): void
    {
        $this->assertArrayHasKey('request_types', (new ReadModelTableLister)->tables(app_path('Domain')));
    }

    public function test_the_rebuild_is_refused_when_request_types_have_rows_but_no_created_event(): void
    {
        $this->insertLegacyRequestTypeRow(['code' => 'business_card', 'name' => '名刺申請'], '1');
        $events = DB::table('stored_events')->count();

        try {
            (new ReadModelRebuilder)->rebuild(false);
            $this->fail('作成イベントの無い行がある間は作り直しを拒否する');
        } catch (RuntimeException $e) {
            $this->assertSame(ReadModelRebuilder::REQUEST_TYPES_GUARD_MESSAGE, $e->getMessage());
        }

        $this->assertSame(1, DB::table('request_types')->count(), '拒否した作り直しは行を消さない');
        $this->assertSame($events, DB::table('stored_events')->count());
        // 試し実行も拒否する。
        $this->expectException(RuntimeException::class);
        (new ReadModelRebuilder)->rebuild(true);
    }

    public function test_the_rebuild_is_allowed_when_there_are_no_rows_or_the_created_event_exists(): void
    {
        $this->assertSame(0, DB::table('request_types')->count());
        (new ReadModelRebuilder)->rebuild(true);

        $this->createRequestType(['code' => 'business_card', 'name' => '名刺申請']);
        $result = (new ReadModelRebuilder)->rebuild(false);

        $this->assertFalse($result['dry_run']);
        $this->assertSame(1, RequestType::query()->count());
    }
}
