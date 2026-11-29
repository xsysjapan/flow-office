<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\LegacyWorkflowDraftedDetector;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\WorkflowDraftedBackOfficeSettingsMigrator;
use App\Domain\EventSourcing\Rebuild\WorkflowDraftedBackOfficeSettingsPlanner;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Models\BackOfficeTask;
use App\Models\BackOfficeWorkflowTaskSetting;
use App\Models\RequestType;
use App\Services\EventSourcing\CorrectionPendingService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 申請時点のバックオフィスの設定の移行(`events:backfill-workflow-drafted-backoffice-settings`)のシナリオテスト
 * (docs/changesets/20261129-workflow-link-tables 論点3・4)。
 *
 * 旧い起票イベント(backofficeTaskSettings が無い)は、新しいコードで起票してから、stored_events の本体の項目を外し、
 * バックオフィスの設定の表を空にして作る(イベントの生の行を旧い形にした状態。移行の前の ReadModel と同じ)。
 * 試し実行・本実行・作り直しの結果・2回目・作り直しの拒否・補正待ち・検証の失敗で全て戻ること・計画の申請種別が無い場合を確かめる。
 */
class WorkflowDraftedBackOfficeSettingsCommandTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const COMMAND = 'events:backfill-workflow-drafted-backoffice-settings';

    /** 旧い起票イベントの数(申請種別マスタを持つ申請。承認済み1・下書き1・汎用の申請1) */
    private const LEGACY_DRAFTS = 3;

    private string $approvedId;

    private string $draftOnlyId;

    private string $noTaskId;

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
        $this->makeLegacyDrafts();
    }

    protected function tearDown(): void
    {
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }

    /** 新しいコードで起票・提出・承認し、そのあと旧い形(本体に項目が無い)に戻す。 */
    private function makeLegacyDrafts(): void
    {
        RequestType::query()->create([
            'code' => 'business_card', 'name' => '名刺申請', 'form_schema' => [], 'is_active' => true,
            'requires_backoffice_task' => true, 'backoffice_task_type' => 'business_card', 'backoffice_department' => '総務部',
            'allowed_status_transitions' => ['not_started' => ['in_review']],
        ]);
        RequestType::query()->create([
            'code' => 'general_request', 'name' => '一般申請', 'form_schema' => [], 'is_active' => true,
            'requires_backoffice_task' => false,
        ]);

        $applicant = $this->createEventUser('Legacy Applicant');
        $approver = $this->createEventUser('Legacy Approver');

        $this->approvedId = $this->draftSubmitApprove('business_card', $applicant->id, $approver->id, '承認済みの名刺申請');
        $this->draftOnlyId = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'business_card', applicantUserId: $applicant->id, title: '下書きの名刺申請', formData: [], approverUserId: $approver->id,
        ))->id;
        $this->noTaskId = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'general_request', applicantUserId: $applicant->id, title: '一般の申請', formData: [], approverUserId: $approver->id,
        ))->id;

        // 旧い形にする: 起票イベントの本体から申請時点の設定を外し、バックオフィスの設定の表を空にする(作り直しで同じになる状態)。
        DB::table('stored_events')->where('event_class', LegacyWorkflowDraftedDetector::EVENT_CLASS)->orderBy('id')->get()->each(function (object $row): void {
            $payload = json_decode((string) $row->event_properties, true);
            unset($payload['backofficeTaskSettings']);
            DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);
        });
        DB::table('backoffice_workflow_task_settings')->delete();
        app(CorrectionPendingService::class)->forget();
    }

    private function draftSubmitApprove(string $code, string $applicantId, string $approverId, string $title): string
    {
        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: $code, applicantUserId: $applicantId, title: $title, formData: [], approverUserId: $approverId,
        ));
        $this->bus()->dispatch(new SubmitWorkflowRequest(workflowRequestId: $draft->id, submittedByUserId: $applicantId, approverUserId: $approverId));
        $this->bus()->dispatch(new ApproveWorkflowRequest(workflowRequestId: $draft->id, approvedByUserId: $approverId));

        return $draft->id;
    }

    /** @return list<array<string, mixed>> */
    private function storedEvents(): array
    {
        return DB::table('stored_events')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** @return list<string> */
    private function backupTables(): array
    {
        return array_values(array_filter(
            array_column(Schema::getTables(), 'name'),
            fn (string $name) => str_starts_with($name, WorkflowDraftedBackOfficeSettingsMigrator::BACKUP_PREFIX),
        ));
    }

    private function correctionLogCount(): int
    {
        return DB::table('stored_event_corrections')->where('correction_key', WorkflowDraftedBackOfficeSettingsMigrator::CORRECTION_KEY)->count();
    }

    /** @return list<array<string, mixed>> バックオフィスの設定の表(内容の列だけ) */
    private function settingsRows(): array
    {
        return DB::table('backoffice_workflow_task_settings')->orderBy('workflow_request_id')->get()
            ->map(fn ($row) => (array) $row)
            ->map(fn (array $row) => collect($row)->except(['created_at', 'updated_at'])->all())
            ->values()->all();
    }

    /** @return list<array<string, mixed>> 履歴の内容(id・時刻の列を除く) */
    private function historyRows(): array
    {
        return DB::table('workflow_request_history_entries')->orderBy('workflow_request_id')->orderBy('action')->get()
            ->map(fn ($row) => collect((array) $row)->except(['id', 'stored_event_id', 'created_at', 'updated_at'])->all())
            ->values()->all();
    }

    public function test_the_detector_counts_only_the_drafts_with_a_request_type_and_without_the_settings(): void
    {
        $this->assertSame(self::LEGACY_DRAFTS, (new LegacyWorkflowDraftedDetector)->count());
        $this->assertTrue(app(CorrectionPendingService::class)->isPending());
    }

    public function test_dry_run_is_the_default_and_changes_nothing(): void
    {
        $events = $this->storedEvents();
        $settings = $this->settingsRows();

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('試し実行(データは変更していません')
            ->expectsOutputToContain('名刺申請')
            ->assertExitCode(0);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame($settings, $this->settingsRows());
        $this->assertSame(0, $this->correctionLogCount());
        $this->assertSame([], $this->backupTables());
        $this->assertSame(self::LEGACY_DRAFTS, (new LegacyWorkflowDraftedDetector)->count(), '旧い行は残る');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_execute_adds_the_settings_at_the_time_of_the_migration_to_every_request_type_draft(): void
    {
        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('起票イベントを書き換え')
            ->assertExitCode(0);

        $this->assertSame(0, (new LegacyWorkflowDraftedDetector)->count());
        $payloads = DB::table('stored_events')->where('event_class', LegacyWorkflowDraftedDetector::EVENT_CLASS)->get()
            ->mapWithKeys(fn ($row) => [$row->aggregate_uuid => json_decode((string) $row->event_properties, true)]);

        $this->assertSame([
            'requiresTask' => true,
            'taskType' => 'business_card',
            'assignedDepartment' => '総務部',
            'requestTypeName' => '名刺申請',
            'allowedStatusTransitions' => ['not_started' => ['in_review']],
        ], $payloads[$this->approvedId]['backofficeTaskSettings']);
        $this->assertSame([
            'requiresTask' => false,
            'taskType' => 'general_affairs',
            'assignedDepartment' => null,
            'requestTypeName' => '一般申請',
            'allowedStatusTransitions' => null,
        ], $payloads[$this->noTaskId]['backofficeTaskSettings']);

        // 表は、起票イベントの値から(requiresTask=true の申請だけ)。
        $rows = BackOfficeWorkflowTaskSetting::query()->orderBy('workflow_request_id')->get();
        $expectedIds = [$this->approvedId, $this->draftOnlyId];
        sort($expectedIds);
        $this->assertSame($expectedIds, $rows->pluck('workflow_request_id')->sort()->values()->all());
        $this->assertSame('承認済みの名刺申請', $rows->firstWhere('workflow_request_id', $this->approvedId)->title);

        // 補正ログ(修正前の本体)と、バックアップ表。
        $this->assertSame(self::LEGACY_DRAFTS, $this->correctionLogCount());
        $this->assertCount(1, $this->backupTables());
    }

    public function test_the_read_model_rebuild_after_the_migration_gives_the_same_content(): void
    {
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);
        $settings = $this->settingsRows();
        $history = $this->historyRows();
        $requests = DB::table('workflow_requests')->orderBy('id')->get()->map(fn ($r) => collect((array) $r)->except(['created_at', 'updated_at'])->all())->values()->all();

        $this->artisan('read-models:rebuild')->assertExitCode(0);

        $this->assertSame($settings, $this->settingsRows());
        $this->assertSame($history, $this->historyRows());
        $this->assertSame($requests, DB::table('workflow_requests')->orderBy('id')->get()->map(fn ($r) => collect((array) $r)->except(['created_at', 'updated_at'])->all())->values()->all());
    }

    public function test_the_approval_creates_the_task_from_the_migrated_settings_after_the_rebuild(): void
    {
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);
        $this->artisan('read-models:rebuild')->assertExitCode(0);

        // 下書きの申請は、移行のあとに承認しても、申請時点の設定(移行の時点のマスタ)でタスクができる。
        $approver = $this->createEventUser('Post Migration Approver');
        $this->bus()->dispatch(new SubmitWorkflowRequest(workflowRequestId: $this->draftOnlyId, submittedByUserId: $this->draftOnlyApplicant(), approverUserId: $approver->id));
        $this->bus()->dispatch(new ApproveWorkflowRequest(workflowRequestId: $this->draftOnlyId, approvedByUserId: $approver->id));

        $task = BackOfficeTask::query()->where('source_id', $this->draftOnlyId)->sole();
        $this->assertSame('名刺申請: 下書きの名刺申請', $task->title);
        $this->assertSame('総務部', $task->assigned_department);
    }

    private function draftOnlyApplicant(): string
    {
        return (string) DB::table('workflow_requests')->where('id', $this->draftOnlyId)->value('applicant_user_id');
    }

    public function test_running_again_changes_nothing(): void
    {
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);
        $events = $this->storedEvents();

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('対象なし')
            ->assertExitCode(0);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame(self::LEGACY_DRAFTS, $this->correctionLogCount());
        $this->assertCount(1, $this->backupTables());
    }

    public function test_the_read_model_rebuild_is_refused_until_the_migration_has_run(): void
    {
        $this->artisan('read-models:rebuild')
            ->expectsOutputToContain('events:migrate-release')
            ->assertExitCode(1);

        $this->assertThrows(fn () => app(ReadModelRebuilder::class)->rebuild(false), RuntimeException::class, 'events:migrate-release');
        $this->assertSame(0, BackOfficeWorkflowTaskSetting::query()->count(), '拒否したので行は作られない');
    }

    public function test_the_correction_pending_state_ends_when_the_migration_has_run(): void
    {
        $this->assertTrue(app(CorrectionPendingService::class)->isPending());

        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);
        app(CorrectionPendingService::class)->forget();

        $this->assertFalse(app(CorrectionPendingService::class)->isPending());
    }

    public function test_the_history_entries_are_the_same_after_the_migration(): void
    {
        $history = $this->historyRows();

        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertSame($history, $this->historyRows());
    }

    public function test_everything_is_rolled_back_when_the_written_settings_do_not_match_the_master(): void
    {
        // 書き込む値を、移行の時点のマスタと違うものにする(検証で不一致になる)。
        $this->app->instance(WorkflowDraftedBackOfficeSettingsPlanner::class, new class extends WorkflowDraftedBackOfficeSettingsPlanner
        {
            public function plan(): array
            {
                $plan = parent::plan();
                foreach ($plan['events'] as $i => $event) {
                    $plan['events'][$i]['after']['backofficeTaskSettings']['assignedDepartment'] = '改ざんした部署';
                }

                return $plan;
            }
        });
        $events = $this->storedEvents();
        $settings = $this->settingsRows();

        // 出力の照合は行を消費するため、同じ行の文言は1つの期待値にまとめる(検証の失敗とロールバックの案内は同じ行)。
        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('ロールバックしたため')
            ->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents(), '書き換えは全て戻る');
        $this->assertSame($settings, $this->settingsRows());
        $this->assertSame(0, $this->correctionLogCount());
        $this->assertSame(self::LEGACY_DRAFTS, (new LegacyWorkflowDraftedDetector)->count());
        $this->assertCount(1, $this->backupTables(), 'バックアップ表は残る');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_everything_is_rolled_back_when_another_read_model_would_change(): void
    {
        // 作り直しで変わる別の表(履歴)に、イベントから作られない行を入れておく(作り直しで消えて変わる)。
        DB::table('workflow_request_history_entries')->insert([
            'stored_event_id' => 999999,
            'workflow_request_id' => $this->approvedId,
            'action' => 'comment',
            'actor_user_id' => null,
            'comment' => '移行の前に入った行',
            'occurred_at' => now(),
        ]);
        $events = $this->storedEvents();
        $history = DB::table('workflow_request_history_entries')->count();

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('バックオフィスの設定以外のテーブルが変わりました')
            ->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame($history, DB::table('workflow_request_history_entries')->count());
        $this->assertSame(0, $this->correctionLogCount());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_the_command_refuses_a_draft_whose_request_type_is_missing_and_changes_nothing(): void
    {
        $id = DB::table('stored_events')->where('event_class', LegacyWorkflowDraftedDetector::EVENT_CLASS)->orderBy('id')->value('id');
        $payload = json_decode((string) DB::table('stored_events')->where('id', $id)->value('event_properties'), true);
        $payload['requestTypeId'] = 999999;
        DB::table('stored_events')->where('id', $id)->update(['event_properties' => json_encode($payload)]);
        $events = $this->storedEvents();

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('申請種別')
            ->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame(0, $this->correctionLogCount());
        $this->assertSame([], $this->backupTables());
    }
}
