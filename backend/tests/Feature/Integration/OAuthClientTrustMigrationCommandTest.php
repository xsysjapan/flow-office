<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Integration\Migration\OAuthClientTrustMigrator;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Domain\Workflow\Commands\CancelWorkflowRequest;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Models\OAuthAutoTrustRule;
use App\Models\OAuthClientState;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 運用コマンド integrations:migrate-oauth-client-trust(変更セット 20261227-oauth-client-trust 仕様確定事項F)のシナリオテスト。
 * 旧イベント(クラスは無い)の生の行を stored_events へ直接入れて、試し実行→本実行→再実行→作り直しまでを通す。SQLiteのテストDBのみ。
 */
class OAuthClientTrustMigrationCommandTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const COMMAND = 'integrations:migrate-oauth-client-trust';

    private const P = '0190c2a4-0000-7000-8000-00000000000a';  // 事前登録(CLI)

    private const A = '0190c2a4-0000-7000-8000-00000000000b';  // 管理者登録・更新済み

    private const T = '0190c2a4-0000-7000-8000-00000000000c';  // 認定→解除→再認定

    private const D = '0190c2a4-0000-7000-8000-00000000000d';  // 削除済み

    private const O = '0190c2a4-0000-7000-8000-00000000000e';  // 孤児(連携だけ)

    private const M = '0190c2a4-0000-7000-8000-00000000000f';  // Muse(接続先の認定だけ)

    private const U = '0190c2a4-0000-7000-8000-000000000010';  // 認定なしのDCR

    private const X = '0190c2a4-0000-7000-8000-000000000011';  // まだ知らないDCR

    private User $admin;

    private User $user;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRebuildHeartbeat();
        config(['read_model_rebuild.claim_wait_seconds' => 0, 'mcp_admin.base_url' => 'https://mcp.test/mcp', 'mcp_admin.shared_secret' => 'secret-for-test-0123456789']);
        Storage::fake('local');
        $this->seedAccessControl();
        $this->admin = $this->createEventAdmin('Admin');
        $this->user = $this->createEventUser('Trust User');
    }

    protected function tearDown(): void
    {
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    private function old(string $class, string $uuid, array $props, string $at): int
    {
        $version = (int) DB::table('stored_events')->where('aggregate_uuid', $uuid)->max('aggregate_version') + 1;

        return DB::table('stored_events')->insertGetId([
            'aggregate_uuid' => $uuid, 'aggregate_version' => $version, 'event_version' => 1, 'event_class' => $class,
            'event_properties' => json_encode($props),
            'meta_data' => json_encode(['created-at' => $at, 'aggregate-root-uuid' => $uuid, 'aggregate-root-version' => $version]),
            'created_at' => $at,
        ]);
    }

    private function integration(?string $clientId, string $name, ?bool $verified, ?array $uris, string $at, string $type = 'mcp_client'): string
    {
        $uuid = (string) \Illuminate\Support\Str::uuid();
        $tokenId = $this->user->createToken('t-'.$uuid)->accessToken->id;
        $this->old('application_integration.registered', $uuid, [
            'ownerType' => 'user', 'ownerUserId' => $this->user->id, 'clientType' => $type, 'clientName' => $name, 'purpose' => null,
            'personalAccessTokenId' => $tokenId, 'scopes' => [], 'registeredByUserId' => $this->user->id, 'operationRoute' => null,
            'clientId' => $clientId, 'isClientVerified' => $verified, 'claimScopes' => null, 'redirectUris' => $uris,
        ], $at);
        // 旧イベントから作られたはずの連携の行(作り直しで変わらないことを確かめる)。
        DB::table('application_integrations')->insert([
            'id' => $uuid, 'owner_type' => 'user', 'owner_user_id' => $this->user->id, 'client_type' => $type, 'client_name' => $name,
            'purpose' => null, 'personal_access_token_id' => $tokenId, 'status' => 'active', 'registered_by_user_id' => $this->user->id,
            'client_id' => $clientId, 'claim_scopes' => null, 'created_at' => $at, 'updated_at' => $at,
        ]);

        return $uuid;
    }

    private function trusted(string $id, string $at, string $by = 'Admin', ?array $uris = null): void
    {
        $this->old('mcp_client.trusted', $id, ['clientId' => $id, 'clientName' => 'n', 'redirectHost' => 'h', 'trustedByUserId' => $this->admin->id, 'trustedByUserName' => $by, 'redirectUris' => $uris], $at);
    }

    private function untrusted(string $id, string $at): void
    {
        $this->old('mcp_client.untrusted', $id, ['clientId' => $id, 'clientName' => 'n', 'redirectHost' => 'h', 'untrustedByUserId' => $this->admin->id, 'untrustedByUserName' => 'Admin'], $at);
    }

    private function destination(string $class, string $uri, string $at, array $extra = []): void
    {
        $id = \Ramsey\Uuid\Uuid::uuid5(\App\Domain\Integration\Support\OAuthRedirectUrl::NAMESPACE, $uri)->toString();
        $this->old($class, 'dest-'.$id, ['destinationId' => $id, 'redirectUri' => $uri, 'label' => 'L-'.$uri, ...$extra], $at);
    }

    private function mcpList(): array
    {
        return [
            ['client_id' => self::P, 'name' => 'Claude', 'redirect_uris' => ['https://claude.ai/cb'], 'is_confidential' => false, 'registration_type' => 'pre_registered'],
            ['client_id' => self::A, 'name' => 'Admin App', 'redirect_uris' => ['https://a.example/cb2'], 'is_confidential' => true, 'registration_type' => 'pre_registered'],
            ['client_id' => self::T, 'name' => 'T App', 'redirect_uris' => ['https://t.example/cb'], 'is_confidential' => false, 'registration_type' => 'dynamic'],
            ['client_id' => self::M, 'name' => 'Muse', 'redirect_uris' => ['https://muse.example/cb'], 'is_confidential' => false, 'registration_type' => 'dynamic'],
            ['client_id' => self::U, 'name' => 'U App', 'redirect_uris' => ['https://u.example/cb'], 'is_confidential' => false, 'registration_type' => 'dynamic'],
            ['client_id' => self::X, 'name' => 'X App', 'redirect_uris' => ['https://x.example/cb'], 'is_confidential' => false, 'registration_type' => 'dynamic'],
        ];
    }

    private function fakeMcp(): void
    {
        $list = $this->mcpList();
        Http::fake(['mcp.test/*' => Http::response(['data' => $list])]);
    }

    /** 本番に近い複合状態を旧イベントで作る。 */
    private function buildLegacyWorld(): array
    {
        $this->integration(self::P, 'Claude', true, ['https://claude.ai/cb'], '2026-12-01 09:00:00');

        $this->old('mcp_client.registered', self::A, ['clientId' => self::A, 'clientName' => 'Admin App', 'redirectUris' => ['https://a.example/cb'], 'isConfidential' => true, 'certify' => true, 'registeredByUserId' => $this->admin->id, 'registeredAt' => '2026-12-02T10:00:00+00:00'], '2026-12-02 10:00:00');
        $this->trusted(self::A, '2026-12-02 10:00:00', 'Admin', ['https://a.example/cb']);
        $this->destination('mcp_destination.trusted', 'https://a.example/cb', '2026-12-02 10:00:00', ['refreshTokenPolicy' => 'rotate', 'trustedByUserId' => $this->admin->id, 'trustedByUserName' => 'Admin']);
        $this->old('mcp_client.updated', self::A, ['clientId' => self::A, 'clientName' => 'Admin App', 'redirectUris' => ['https://a.example/cb2'], 'updatedByUserId' => $this->admin->id], '2026-12-03 10:00:00');

        $this->integration(self::T, 'T App', false, ['https://t.example/cb'], '2026-12-04 09:00:00');
        $this->trusted(self::T, '2026-12-04 10:00:00', 'Admin', ['https://t.example/cb']);
        $this->destination('mcp_destination.trusted', 'https://t.example/cb', '2026-12-04 10:00:00', ['refreshTokenPolicy' => 'rotate', 'trustedByUserId' => $this->admin->id, 'trustedByUserName' => 'Admin']);
        $this->untrusted(self::T, '2026-12-05 10:00:00');
        $this->destination('mcp_destination.untrusted', 'https://t.example/cb', '2026-12-05 10:00:01', ['untrustedByUserId' => $this->admin->id, 'untrustedByUserName' => 'Admin']);
        $this->trusted(self::T, '2026-12-06 10:00:00', 'Admin2', ['https://t.example/cb']);

        $this->old('mcp_client.registered', self::D, ['clientId' => self::D, 'clientName' => 'Deleted App', 'redirectUris' => ['https://d.example/cb'], 'isConfidential' => false, 'certify' => true, 'registeredByUserId' => $this->admin->id, 'registeredAt' => '2026-12-02T11:00:00+00:00'], '2026-12-02 11:00:00');
        $this->trusted(self::D, '2026-12-02 11:00:00');
        $this->old('mcp_client.deleted', self::D, ['clientId' => self::D, 'clientName' => 'Deleted App', 'deletedByUserId' => $this->admin->id], '2026-12-07 10:00:00');

        $this->integration(self::O, 'Gone app', false, null, '2026-12-08 09:00:00');

        $this->destination('mcp_destination.trusted', 'https://muse.example/cb', '2026-12-09 09:00:00', ['refreshTokenPolicy' => 'rotate', 'trustedByUserId' => $this->admin->id, 'trustedByUserName' => 'Admin']);
        $this->destination('mcp_destination.refresh_policy_changed', 'https://muse.example/cb', '2026-12-09 09:30:00', ['previousRefreshTokenPolicy' => 'rotate', 'refreshTokenPolicy' => 'reuse', 'changedByUserId' => $this->admin->id, 'changedByUserName' => 'Admin']);
        $this->integration(self::M, 'Muse', false, ['https://muse.example/cb'], '2026-12-09 10:00:00');

        $this->integration(self::U, 'U App', false, ['https://u.example/cb'], '2026-12-10 09:00:00');
        $this->integration(null, 'personal', null, null, '2026-12-10 10:00:00', 'personal_token');

        // 認定の依頼: 未完了(下書き)と、完了済み(取り下げ済み)。
        $bus = app(CommandBus::class);
        $open = $bus->dispatch(new DraftWorkflowRequest(null, $this->user->id, '認定の依頼', ['client_name' => 'U App'], $this->admin->id, 'mcp_client', self::U));
        $done = $bus->dispatch(new DraftWorkflowRequest(null, $this->user->id, '認定の依頼2', ['client_name' => 'U App'], $this->admin->id, 'mcp_client', self::U));
        $bus->dispatch(new CancelWorkflowRequest($done->id, $this->user->id, '取り下げ'));
        $this->old('mcp_client.trust_requested', self::U, ['clientId' => self::U, 'clientName' => 'U App', 'redirectHost' => 'u.example', 'requesterUserId' => $this->user->id, 'approverUserId' => $this->admin->id, 'purpose' => 'p', 'redirectUris' => ['https://u.example/cb']], '2026-12-10 11:00:00');

        return [$open->id, $done->id];
    }

    private function oldCount(): int
    {
        return DB::table('stored_events')->where('event_class', 'like', 'mcp_client.%')->orWhere('event_class', 'like', 'mcp_destination.%')->count();
    }

    /** 移行前の判定(旧コードの規則)。 */
    private function expectedTrust(): array
    {
        return [self::P => true, self::A => true, self::T => true, self::M => true, self::U => false, self::X => false];
    }

    public function test_dry_run_changes_nothing_and_saves_the_snapshot(): void
    {
        $this->buildLegacyWorld();
        $this->fakeMcp();
        $before = DB::table('stored_events')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->artisan(self::COMMAND)->expectsOutputToContain('試し実行')->assertSuccessful();

        $this->assertSame($before, DB::table('stored_events')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame(0, OAuthClientState::query()->count());
        Storage::disk('local')->assertExists(\App\Domain\Integration\Migration\OAuthClientTrustMigrator::SNAPSHOT_PATH);
    }

    public function test_execute_rebuilds_history_preserves_judgments_and_is_idempotent(): void
    {
        [$openId, $doneId] = $this->buildLegacyWorld();
        $this->fakeMcp();
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->artisan(self::COMMAND, ['--execute' => true])->assertSuccessful();

        // 旧イベントは1件も残らない。連携の登録イベントは preRegistered に改名され、redirectUris は残る。
        $this->assertSame(0, $this->oldCount());
        $this->assertSame(0, DB::table('stored_events')->where('event_properties', 'like', '%isClientVerified%')->count());
        $p = DB::table('stored_events')->where('event_class', 'application_integration.registered')->orderBy('id')->first();
        $props = json_decode($p->event_properties, true);
        $this->assertTrue($props['preRegistered']);
        $this->assertSame(['https://claude.ai/cb'], $props['redirectUris']);

        // 移行前後で判定が変わらない。
        $policy = app(ApplicationClientTrustPolicy::class);
        $uris = collect($this->mcpList())->keyBy('client_id');
        foreach ($this->expectedTrust() as $id => $expected) {
            $c = $uris[$id];
            $this->assertSame($expected, $policy->stateOf($id, $c['redirect_uris'], $c['registration_type'] === 'pre_registered', $c['name'])->trusted, $id);
        }

        // 状態: 事前登録・管理者登録(更新済み)・認定→解除→再認定・削除済み・孤児・Muse(ルールで信頼済み)・未信頼。
        $states = OAuthClientState::query()->get()->keyBy('client_id');
        $this->assertSame('pre_registered', $states[self::P]->trust_basis);
        $this->assertSame('admin_registered', $states[self::A]->trust_basis);
        $this->assertTrue($states[self::A]->is_confidential);
        $this->assertSame('Admin', $states[self::A]->trusted_changed_by_user_name);
        $this->assertSame(['https://a.example/cb2'], $states[self::A]->redirect_uris);
        $this->assertTrue($states[self::T]->trusted);
        $this->assertSame('migrated', $states[self::T]->trust_basis);
        $this->assertSame('Admin2', $states[self::T]->trusted_changed_by_user_name);
        $this->assertArrayNotHasKey(self::D, $states->all());
        $this->assertFalse($states[self::O]->trusted);
        $this->assertSame('Gone app', $states[self::O]->client_name);
        $this->assertSame([], $states[self::O]->redirect_uris);
        $this->assertTrue($states[self::M]->trusted);
        $this->assertSame('rule', $states[self::M]->trust_basis);
        $this->assertSame('reuse', $states[self::M]->refresh_token_policy);
        $this->assertFalse($states[self::U]->trusted);
        $this->assertArrayNotHasKey(self::X, $states->all());
        $this->assertSame('2026-12-08 09:00:00', $states[self::O]->recorded_at->format('Y-m-d H:i:s'));

        // 版は集約ごとに1から連続する。
        foreach (DB::table('stored_events')->where('event_class', 'like', 'oauth_%')->distinct()->pluck('aggregate_uuid') as $uuid) {
            $versions = DB::table('stored_events')->where('aggregate_uuid', $uuid)->orderBy('aggregate_version')->pluck('aggregate_version')->map(fn ($v) => (int) $v)->all();
            $this->assertSame(range(1, count($versions)), $versions);
        }

        // ルール: 認定された接続先は migrated(Museはリフレッシュトークンの更新方式の最後の値)、T は解除されて自動作成(未信頼)、ルールの無いURLは自動作成。
        $rules = OAuthAutoTrustRule::query()->get()->keyBy('redirect_url');
        $this->assertSame('migrated', $rules['https://muse.example/cb']->source);
        $this->assertTrue($rules['https://muse.example/cb']->initial_trusted);
        $this->assertSame('reuse', $rules['https://muse.example/cb']->initial_refresh_token_policy);
        $this->assertSame('migrated', $rules['https://a.example/cb']->source);
        $this->assertSame('auto', $rules['https://u.example/cb']->source);
        $this->assertFalse($rules['https://u.example/cb']->initial_trusted);
        $this->assertNull($rules['https://u.example/cb']->created_by_user_id);
        $this->assertSame('auto', $rules['https://t.example/cb']->source);
        $this->assertArrayNotHasKey('https://x.example/cb', $rules->all());

        // 認定の依頼: 未完了は取り下げ、完了済みは触らない。
        $this->assertSame('cancelled', WorkflowRequest::query()->find($openId)->status);
        $this->assertSame(1, DB::table('stored_events')->where('aggregate_uuid', $doneId)->where('event_class', 'workflow_request.cancelled')->count());

        // 作り直しで同じ結果(差分0)。
        $this->assertSame(0, app(ReadModelRebuilder::class)->rebuild(true)['changed_tables']);

        // 再実行は対象なし(冪等)。
        $count = DB::table('stored_events')->count();
        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('対象なし')->assertSuccessful();
        $this->assertSame($count, DB::table('stored_events')->count());
    }

    public function test_stops_when_mcp_is_unreachable_without_changing_anything(): void
    {
        $this->buildLegacyWorld();
        Http::fake(fn () => throw new ConnectionException('down'));
        $old = $this->oldCount();

        $this->artisan(self::COMMAND)->assertFailed();

        $this->assertSame($old, $this->oldCount());
        Storage::disk('local')->assertMissing(\App\Domain\Integration\Migration\OAuthClientTrustMigrator::SNAPSHOT_PATH);
    }

    public function test_dry_run_stops_when_the_snapshot_cannot_be_saved(): void
    {
        $this->buildLegacyWorld();
        $this->fakeMcp();
        $old = $this->oldCount();
        $before = DB::table('stored_events')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        // 保存先のディレクトリをファイルで塞ぎ、書き込めない状態にする
        Storage::disk('local')->put('oauth-client-trust-migration', 'blocker');

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('スナップショットを保存できませんでした。保存先: '.Storage::disk('local')->path(\App\Domain\Integration\Migration\OAuthClientTrustMigrator::SNAPSHOT_PATH))
            ->assertFailed();

        $this->assertSame($old, $this->oldCount());
        $this->assertSame($before, DB::table('stored_events')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        // 続く本実行は(保存できなくても)取得した一覧で続けて成功し、警告が出る
        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('本実行は取得した一覧で続けます')
            ->assertSuccessful();
        $this->assertSame(0, $this->oldCount());
    }

    public function test_execute_without_dry_run_fetches_the_list_and_succeeds(): void
    {
        $this->buildLegacyWorld();
        $this->fakeMcp();
        Storage::disk('local')->assertMissing(OAuthClientTrustMigrator::SNAPSHOT_PATH);

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('試し実行がなかったため、実行時のmcpの一覧(6件)を使いました')
            ->assertSuccessful();

        $this->assertSame(0, $this->oldCount());
        $this->assertTrue(OAuthClientState::query()->find(self::T)->trusted);
        $this->assertNotNull(DB::table('stored_events')->where('event_class', 'oauth_client.recorded')->first());
        Http::assertSentCount(1);
    }

    public function test_execute_refetches_the_list_when_events_increased_after_the_dry_run(): void
    {
        $this->buildLegacyWorld();
        $this->fakeMcp();

        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->old('mcp_client.trusted', self::U, ['clientId' => self::U, 'clientName' => 'U', 'redirectHost' => 'h', 'trustedByUserId' => $this->admin->id, 'trustedByUserName' => 'Admin'], '2026-12-11 09:00:00');
        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('試し実行のあとに関係するイベントが増えたため、実行時のmcpの一覧を取り直しました')
            ->assertSuccessful();

        $this->assertSame(0, $this->oldCount());
        $this->assertTrue(OAuthClientState::query()->find(self::U)->trusted);
        Http::assertSentCount(2);
    }

    public function test_execute_does_not_contact_mcp_when_the_snapshot_matches(): void
    {
        $this->buildLegacyWorld();
        $this->fakeMcp();

        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
        $this->artisan(self::COMMAND, ['--execute' => true])->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertSame(0, $this->oldCount());
    }

    public function test_execute_without_snapshot_stops_when_mcp_is_unreachable_without_changing_anything(): void
    {
        $this->buildLegacyWorld();
        Http::fake(fn () => throw new ConnectionException('down'));
        $old = $this->oldCount();
        $before = DB::table('stored_events')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->artisan(self::COMMAND, ['--execute' => true])->assertFailed();

        $this->assertSame($old, $this->oldCount());
        $this->assertSame($before, DB::table('stored_events')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame(0, OAuthClientState::query()->count());
    }

    public function test_execute_continues_with_a_warning_when_the_snapshot_cannot_be_saved(): void
    {
        $this->buildLegacyWorld();
        $this->fakeMcp();
        Storage::disk('local')->put('oauth-client-trust-migration', 'blocker');

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('スナップショットを保存できませんでした(保存先: ')
            ->assertSuccessful();

        $this->assertSame(0, $this->oldCount());
        $this->assertTrue(OAuthClientState::query()->find(self::T)->trusted);
    }

    public function test_untrust_that_did_not_change_the_old_judgment_is_not_migrated(): void
    {
        $v = '0190c2a4-0000-7000-8000-000000000020';
        $w = '0190c2a4-0000-7000-8000-000000000021';
        $this->buildLegacyWorld();
        // V: 認定→解除したが、接続先の認定は残る(旧い規則では信頼済み)。
        $this->integration($v, 'V App', false, ['https://v.example/cb'], '2026-12-11 09:00:00');
        $this->destination('mcp_destination.trusted', 'https://v.example/cb', '2026-12-11 09:30:00', ['refreshTokenPolicy' => 'rotate', 'trustedByUserId' => $this->admin->id, 'trustedByUserName' => 'Admin']);
        $this->trusted($v, '2026-12-11 10:00:00');
        $this->untrusted($v, '2026-12-11 11:00:00');
        // W: 事前登録→認定→解除(事前登録なので旧い規則では信頼済み)。
        $this->integration($w, 'W App', true, ['https://w.example/cb'], '2026-12-12 09:00:00');
        $this->trusted($w, '2026-12-12 10:00:00');
        $this->untrusted($w, '2026-12-12 11:00:00');
        $list = [...$this->mcpList(),
            ['client_id' => $v, 'name' => 'V App', 'redirect_uris' => ['https://v.example/cb'], 'is_confidential' => false, 'registration_type' => 'dynamic'],
            ['client_id' => $w, 'name' => 'W App', 'redirect_uris' => ['https://w.example/cb'], 'is_confidential' => false, 'registration_type' => 'pre_registered'],
        ];
        Http::fake(['mcp.test/*' => Http::response(['data' => $list])]);

        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->artisan(self::COMMAND, ['--execute' => true])->assertSuccessful();

        $policy = app(ApplicationClientTrustPolicy::class);
        foreach ([$v => false, $w => true] as $id => $pre) {
            $state = $policy->stateOf($id, collect($list)->firstWhere('client_id', $id)['redirect_uris'], $pre, 'x');
            $this->assertTrue($state->trusted, $id);
            $this->assertTrue($state->recorded, $id);
        }
        $states = OAuthClientState::query()->get()->keyBy('client_id');
        $this->assertSame('rule', $states[$v]->trust_basis);
        $this->assertSame('pre_registered', $states[$w]->trust_basis);
        $this->assertSame(0, DB::table('stored_events')->whereIn('aggregate_uuid', [$v, $w])->whereIn('event_class', ['oauth_client.trusted', 'oauth_client.untrusted'])->count());
    }

    public function test_registered_without_certify_but_with_certified_destination_becomes_trusted_as_migrated(): void
    {
        $this->buildLegacyWorld();
        // 管理者が「信頼しない」で登録したが、接続先は認定済み: 旧い規則では信頼済み。移行後も信頼済み(basis=migrated)に合わせる。
        $z = '0190c2a4-0000-7000-8000-000000000022';
        $this->old('mcp_client.registered', $z, ['clientId' => $z, 'clientName' => 'Z', 'redirectUris' => ['https://z.example/cb'], 'isConfidential' => false, 'certify' => false, 'registeredByUserId' => $this->admin->id, 'registeredAt' => '2026-12-11T09:00:00+00:00'], '2026-12-11 09:00:00');
        $this->destination('mcp_destination.trusted', 'https://z.example/cb', '2026-12-11 09:30:00', ['refreshTokenPolicy' => 'rotate', 'trustedByUserId' => $this->admin->id, 'trustedByUserName' => 'DestAdmin']);
        $list = [...$this->mcpList(), ['client_id' => $z, 'name' => 'Z', 'redirect_uris' => ['https://z.example/cb'], 'is_confidential' => false, 'registration_type' => 'dynamic']];
        Http::fake(['mcp.test/*' => Http::response(['data' => $list])]);

        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->artisan(self::COMMAND, ['--execute' => true])->assertSuccessful();

        $state = OAuthClientState::query()->find($z);
        $this->assertTrue($state->trusted);
        $this->assertSame('migrated', $state->trust_basis);
        $this->assertSame('DestAdmin', $state->trusted_changed_by_user_name);
        $classes = DB::table('stored_events')->where('aggregate_uuid', $z)->orderBy('aggregate_version')->pluck('event_class')->all();
        $this->assertSame(['oauth_client.registered', 'oauth_client.trusted'], $classes);
        $this->assertTrue(app(ApplicationClientTrustPolicy::class)->stateOf($z, ['https://z.example/cb'], false, 'Z')->trusted);
        $this->assertSame(0, app(ReadModelRebuilder::class)->rebuild(true)['changed_tables']);
    }

    public function test_a_failure_during_execute_rolls_everything_back(): void
    {
        [$openId] = $this->buildLegacyWorld();
        $this->fakeMcp();
        $this->artisan(self::COMMAND)->assertSuccessful();
        $old = $this->oldCount();
        $total = DB::table('stored_events')->count();

        $this->app->bind(ReadModelRebuilder::class, fn () => new class extends ReadModelRebuilder
        {
            public function rebuild(bool $dryRun, ?float $startedAt = null, ?callable $inspect = null): array
            {
                throw new RuntimeException('injected failure');
            }
        });
        $this->artisan(self::COMMAND, ['--execute' => true])->assertFailed();

        $this->assertSame($old, $this->oldCount());
        $this->assertSame($total, DB::table('stored_events')->count());
        $this->assertSame('draft', WorkflowRequest::query()->find($openId)->status);
        $this->assertTrue(DB::table('stored_events')->where('event_properties', 'like', '%isClientVerified%')->exists());
    }
}
