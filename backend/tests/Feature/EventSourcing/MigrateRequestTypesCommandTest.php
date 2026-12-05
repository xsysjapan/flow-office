<?php

namespace Tests\Feature\EventSourcing;

use App\Console\AdminCommandRegistry;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Workflow\Aggregates\WorkflowRequestAggregate;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Support\RequestTypeIds;
use App\Models\RequestType;
use App\Models\WorkflowRequest;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\CreatesRequestTypes;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * 運用コマンド events:migrate-request-types(旧形式の申請種別を、イベントから作る状態へ移す。一回限り)のシナリオテスト。
 * 旧形式のデータ(整数の requestTypeId・作成イベントの無い行・整数の request_types.id)から実行し、作り直しても同じ結果になること、
 * 問題(未知のID・重複 code・code の欠落・requestTypeCode の食い違い)では何も書かずに止まること、試し実行で何も変わらないことを確かめる。
 * 実際に全テーブルを空にして再生するので DatabaseMigrations を使う。
 */
class MigrateRequestTypesCommandTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use CreatesRequestTypes;
    use DatabaseMigrations;

    private const COMMAND = 'events:migrate-request-types';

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
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    /**
     * 旧形式のデータを作る: 申請種別2件(business_card=1, general_request=2)・起票3件(business_card×2, general_request×1)と、
     * 申請種別を持たない起票1件。いったん Command で作ってから、旧形式(作成イベントなし・整数のID)へ書き換える。
     *
     * @return array{drafts: list<string>, subjectDraft: string}
     */
    private function buildLegacyWorld(): array
    {
        $applicant = $this->createEventUser('Applicant');
        $this->createRequestType([
            'code' => 'business_card', 'name' => '名刺申請', 'form_schema' => [['key' => 'quantity', 'type' => 'number']],
            'requires_backoffice_task' => true, 'backoffice_task_type' => 'business_card', 'backoffice_department' => '総務部',
            'allowed_status_transitions' => ['not_started' => ['in_review']],
        ]);
        $this->createRequestType(['code' => 'general_request', 'name' => '一般申請', 'requires_attachment' => true, 'eligible_role_codes' => null]);

        $bus = app(CommandBus::class);
        $drafts = [];
        foreach (['business_card', 'business_card', 'general_request'] as $code) {
            $drafts[] = (string) $bus->dispatch(new DraftWorkflowRequest($code, $applicant->id, '申請', ['detail' => 'x'], null))->id;
        }
        $subjectDraft = (string) Str::uuid();
        WorkflowRequestAggregate::retrieve($subjectDraft)->draft(
            requestTypeId: null, requestTypeCode: null, applicantUserId: $applicant->id, title: '他ドメインの申請',
            formData: [], approverUserId: null, subjectType: 'compensatory_leave_request', subjectId: (string) Str::uuid(),
        )->persist();

        // 旧形式へ: 作成イベントを消し、requestTypeId を整数に、request_types.id と workflow_requests.request_type_id を整数(文字列)にする。
        DB::table('stored_events')->whereIn('event_class', ['request_type.created', 'request_type.updated'])->delete();
        $legacy = ['business_card' => '1', 'general_request' => '2'];
        $drafted = DB::table('stored_events')->where('event_class', 'workflow_request.drafted')->get();
        foreach ($drafted as $event) {
            $properties = json_decode((string) $event->event_properties, true);
            if ($properties['requestTypeCode'] !== null) {
                $properties['requestTypeId'] = (int) $legacy[$properties['requestTypeCode']];
                DB::table('stored_events')->where('id', $event->id)->update(['event_properties' => json_encode($properties, JSON_UNESCAPED_UNICODE)]);
            }
        }
        Schema::disableForeignKeyConstraints();
        foreach ($legacy as $code => $legacyId) {
            DB::table('request_types')->where('code', $code)->update(['id' => $legacyId]);
            DB::table('workflow_requests')->where('request_type_id', RequestTypeIds::uuid($code))->update(['request_type_id' => $legacyId]);
        }
        Schema::enableForeignKeyConstraints();

        return ['drafts' => $drafts, 'subjectDraft' => $subjectDraft];
    }

    /** @return array{events: int, hash: string, types: array<int, array<string, mixed>>, requests: array<string, ?string>} */
    private function state(): array
    {
        return [
            'events' => DB::table('stored_events')->count(),
            'hash' => md5(json_encode(DB::table('stored_events')->orderBy('id')->get(['id', 'event_class', 'event_properties'])->all())),
            'types' => RequestType::query()->orderBy('code')->get()->map(fn (RequestType $t) => $t->only([
                'id', 'code', 'name', 'description', 'form_schema', 'requires_attachment', 'attachment_max_size_kb',
                'attachment_allowed_extensions', 'eligible_role_codes', 'requires_backoffice_task', 'backoffice_task_type',
                'backoffice_department', 'allowed_status_transitions', 'is_active',
            ]))->all(),
            'requests' => DB::table('workflow_requests')->pluck('request_type_id', 'id')->map(fn ($v) => $v === null ? null : (string) $v)->all(),
        ];
    }

    /** @return array{int, string} 終了コードと出力 */
    private function runCommand(bool $execute): array
    {
        $code = Artisan::call(self::COMMAND, $execute ? ['--execute' => true] : []);

        return [$code, Artisan::output()];
    }

    private function backupTables(): array
    {
        return array_values(array_filter(
            array_map(fn ($t) => $t->name ?? $t->tablename ?? null, DB::select("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'stored_events_backup_%'")),
        ));
    }

    public function test_the_command_is_an_admin_executable_maintenance_command(): void
    {
        $this->assertNotNull(app(AdminCommandRegistry::class)->find(self::COMMAND));
        $this->assertContains(self::COMMAND, ReadModelRebuildRunService::MAINTENANCE_COMMANDS);
    }

    // sqlite-only: 補助(backupTables)がSQLiteのsqlite_masterを直接読む。
    #[Group('sqlite-only')]
    public function test_the_dry_run_prints_the_plan_and_changes_nothing(): void
    {
        $this->buildLegacyWorld();
        $before = $this->state();

        [$code, $output] = $this->runCommand(false);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('試し実行', $output);
        $this->assertStringContainsString(RequestTypeIds::uuid('business_card'), $output);
        $this->assertSame($before, $this->state(), '試し実行は何も書き換えない');
        $this->assertSame([], $this->backupTables());
        $this->assertSame(0, DB::table('stored_event_corrections')->count());
        $this->assertSame('1', DB::table('request_types')->where('code', 'business_card')->value('id'));
    }

    // sqlite-only: 補助(backupTables)がSQLiteのsqlite_masterを直接読む。
    #[Group('sqlite-only')]
    public function test_the_execution_migrates_the_legacy_data_and_a_later_rebuild_gives_the_same_result(): void
    {
        $world = $this->buildLegacyWorld();
        $before = $this->state();
        $this->assertSame(['1', '1', '2', null], array_values(array_map(fn ($id) => WorkflowRequest::query()->findOrFail($id)->request_type_id, [...$world['drafts'], $world['subjectDraft']])));

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        // 作成イベントが2件、末尾に追記された(集約ID = uuid5(code))。
        $created = DB::table('stored_events')->where('event_class', 'request_type.created')->orderBy('id')->get();
        $this->assertSame([RequestTypeIds::uuid('business_card'), RequestTypeIds::uuid('general_request')], $created->pluck('aggregate_uuid')->all());
        $this->assertGreaterThan(DB::table('stored_events')->where('event_class', 'workflow_request.drafted')->max('id'), $created->min('id'));
        $this->assertSame($before['events'] + 2, DB::table('stored_events')->count());

        // 過去の起票イベントの requestTypeId が UUID に。requestTypeCode は残り、申請種別を持たない起票は null のまま。
        $payloads = [];
        foreach ([...$world['drafts'], $world['subjectDraft']] as $id) {
            $payloads[] = json_decode((string) DB::table('stored_events')->where('aggregate_uuid', $id)->where('event_class', 'workflow_request.drafted')->value('event_properties'), true);
        }
        $this->assertSame(
            [RequestTypeIds::uuid('business_card'), RequestTypeIds::uuid('business_card'), RequestTypeIds::uuid('general_request'), null],
            array_column($payloads, 'requestTypeId'),
        );
        $this->assertSame(['business_card', 'business_card', 'general_request', null], array_column($payloads, 'requestTypeCode'));
        $this->assertSame(3, DB::table('stored_event_corrections')->where('correction_key', 'request-type-ids-20261205')->count());
        $this->assertCount(1, $this->backupTables());

        // request_types は id だけが UUID になり、内容は同じ。workflow_requests の request_type_id は旧整数→UUIDの対応どおり。
        $after = $this->state();
        $this->assertSame(
            array_map(fn (array $row) => ['id' => RequestTypeIds::uuid($row['code'])] + $row, $before['types']),
            $after['types'],
        );
        $expectedRequests = array_map(fn (?string $id) => match ($id) {
            '1' => RequestTypeIds::uuid('business_card'),
            '2' => RequestTypeIds::uuid('general_request'),
            default => $id,
        }, $before['requests']);
        $this->assertSame($expectedRequests, $after['requests']);

        // その後に作り直しても同じ結果(2回目の変更のあるテーブルが0件)。
        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($after['types'], $this->state()['types']);
        $this->assertSame($after['requests'], $this->state()['requests']);
        $this->assertSame(0, (new ReadModelRebuilder)->rebuild(false)['changed_tables']);
    }

    // sqlite-only: 補助(backupTables)がSQLiteのsqlite_masterを直接読む。
    #[Group('sqlite-only')]
    public function test_running_it_again_does_nothing(): void
    {
        $this->buildLegacyWorld();
        $this->runCommand(true);
        $after = $this->state();
        $backups = $this->backupTables();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('対象なし', $output);
        $this->assertSame($after, $this->state());
        $this->assertSame($backups, $this->backupTables());
    }

    // sqlite-only: 補助(backupTables)がSQLiteのsqlite_masterを直接読む。
    #[Group('sqlite-only')]
    public function test_an_unknown_integer_request_type_id_stops_without_changing_anything(): void
    {
        $this->buildLegacyWorld();
        $event = DB::table('stored_events')->where('event_class', 'workflow_request.drafted')->orderBy('id')->first();
        $properties = json_decode((string) $event->event_properties, true);
        $properties['requestTypeId'] = 99;
        DB::table('stored_events')->where('id', $event->id)->update(['event_properties' => json_encode($properties)]);
        $before = $this->state();

        foreach ([false, true] as $execute) {
            [$code, $output] = $this->runCommand($execute);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('requestTypeId=99', $output);
            $this->assertSame($before, $this->state(), '問題があれば何も書かない');
        }
        $this->assertSame([], $this->backupTables());
    }

    public function test_a_request_type_code_that_differs_from_the_current_code_stops(): void
    {
        $this->buildLegacyWorld();
        $event = DB::table('stored_events')->where('event_class', 'workflow_request.drafted')->whereNotNull(DB::raw("json_extract(event_properties, '$.requestTypeCode')"))->orderBy('id')->first();
        $properties = json_decode((string) $event->event_properties, true);
        $properties['requestTypeCode'] = 'renamed_code';
        DB::table('stored_events')->where('id', $event->id)->update(['event_properties' => json_encode($properties)]);
        $before = $this->state();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('renamed_code', $output);
        $this->assertSame($before, $this->state());
    }

    public function test_a_duplicate_code_and_a_missing_code_stop(): void
    {
        $this->buildLegacyWorld();
        Schema::table('request_types', fn ($table) => $table->dropUnique(['code']));
        $this->insertLegacyRequestTypeRow(['code' => 'business_card', 'name' => '重複'], '3');
        $before = $this->state();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('重複', $output);
        $this->assertSame($before, $this->state());

        DB::table('request_types')->where('id', '3')->update(['code' => '']);
        $before = $this->state();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('code が空', $output);
        $this->assertSame($before, $this->state());
    }

    public function test_it_can_be_run_again_after_the_event_rewrite_alone_was_done(): void
    {
        // 起票イベントの書き換えの一部だけが済んでいる状態(途中で止まった後)から再実行しても、最後は同じ結果になる。
        $world = $this->buildLegacyWorld();
        $before = $this->state();
        $first = DB::table('stored_events')->where('aggregate_uuid', $world['drafts'][0])->where('event_class', 'workflow_request.drafted')->first();
        $properties = json_decode((string) $first->event_properties, true);
        $properties['requestTypeId'] = RequestTypeIds::uuid('business_card');
        DB::table('stored_events')->where('id', $first->id)->update(['event_properties' => json_encode($properties)]);

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        $this->assertSame(2, DB::table('stored_event_corrections')->count(), '残りの2件だけを書き換える');
        $after = $this->state();
        $this->assertSame(
            array_map(fn (array $row) => ['id' => RequestTypeIds::uuid($row['code'])] + $row, $before['types']),
            $after['types'],
        );
        $this->assertSame(RequestTypeIds::uuid('business_card'), $after['requests'][$world['drafts'][0]]);
        $this->assertSame(RequestTypeIds::uuid('general_request'), $after['requests'][$world['drafts'][2]]);
    }
}
