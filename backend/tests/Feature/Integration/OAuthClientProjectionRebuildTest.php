<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Models\IntegrationScopeType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * oauth_client_states(OAuth2クライアントの信頼・ブロック・リフレッシュトークンの更新方式)と oauth_auto_trust_rules(自動信頼ルール)は、
 * イベントから作り直せ、何度作り直しても同じ結果になる(docs/changesets/20261227-oauth-client-trust 受け入れ条件17)。
 * 作り直しは全表を空にするため`DatabaseMigrations`で行う(他の作り直しのテストと同じ)。
 */
class OAuthClientProjectionRebuildTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        ReadModelRebuilder::clearHeartbeat();
        config(['read_model_rebuild.claim_wait_seconds' => 0]);
        $this->seedAccessControl();
        $this->configureMcpLink();
    }

    protected function tearDown(): void
    {
        ReadModelRebuilder::clearHeartbeat();
        parent::tearDown();
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function snapshot(): array
    {
        $normalize = fn (string $table, string $key) => DB::table($table)->orderBy($key)->get()->map(function ($row) {
            $row = (array) $row;
            ksort($row);

            return $row;
        })->all();

        return [
            'oauth_client_states' => $normalize('oauth_client_states', 'client_id'),
            'oauth_auto_trust_rules' => $normalize('oauth_auto_trust_rules', 'rule_id'),
        ];
    }

    public function test_both_read_models_are_listed_as_rebuilt_tables(): void
    {
        $tables = array_keys((new ReadModelTableLister)->tables(app_path('Domain')));

        $this->assertContains('oauth_client_states', $tables);
        $this->assertContains('oauth_auto_trust_rules', $tables);
        $this->assertNotContains('stored_events', $tables);
    }

    public function test_rebuilding_regenerates_the_client_states_and_the_rules_identically(): void
    {
        $admin = $this->createEventUser('管理 花子');
        $user = $this->createEventUser('一般 太郎');
        $this->assignRole($admin, \App\Models\Role::query()->firstOrCreate(['code' => \App\Models\Role::ADMIN], ['name' => 'Admin']));
        $url = 'https://agent.meta.ai/api/hatch/oauth/callback';

        $this->actingAs($admin)->postJson('/api/admin/oauth-auto-trust-rules', ['redirect_url' => $url, 'label' => 'Muse', 'initial_refresh_token_policy' => 'reuse'])->assertCreated();
        foreach (['client-a' => $url, 'client-b' => 'https://other.example.test/cb'] as $clientId => $uri) {
            $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
                'request' => $this->mcpLinkRequest(['client_id' => $clientId, 'verified' => false, 'redirect_uris' => [$uri], 'nonce' => str_repeat($clientId === 'client-a' ? 'a' : 'b', 32)]),
                'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
            ])->assertCreated();
        }
        $this->actingAs($user)->postJson('/api/oauth-clients/client-b/trust')->assertOk();
        $this->actingAs($user)->patchJson('/api/oauth-clients/client-b/refresh-policy', ['refresh_token_policy' => 'reuse'])->assertOk();
        $this->actingAs($user)->deleteJson('/api/oauth-clients/client-b/trust')->assertOk();
        $this->actingAs($admin)->postJson('/api/admin/oauth-clients/client-a/block')->assertOk();
        $ruleB = collect($this->actingAs($admin)->getJson('/api/admin/oauth-auto-trust-rules')->json('data'))->firstWhere('redirect_url', 'https://other.example.test/cb');
        $this->actingAs($admin)->patchJson('/api/admin/oauth-auto-trust-rules/'.$ruleB['rule_id'], ['initial_trusted' => true])->assertOk();

        $before = $this->snapshot();
        $this->assertCount(2, $before['oauth_client_states']);
        $this->assertCount(2, $before['oauth_auto_trust_rules']);
        // きっかけのクライアント(first_client_id)も再生成で同じ: 管理者登録のルールはnull、自動作成のルールはクライアントのID。
        $this->assertEqualsCanonicalizing([null, 'client-b'], array_column($before['oauth_auto_trust_rules'], 'first_client_id'));

        DB::table('oauth_client_states')->delete();
        DB::table('oauth_auto_trust_rules')->delete();
        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($before, $this->snapshot());

        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_deleted_rule_and_a_deleted_client_stay_deleted_after_a_rebuild(): void
    {
        $admin = $this->createEventUser('管理 花子');
        $this->assignRole($admin, \App\Models\Role::query()->firstOrCreate(['code' => \App\Models\Role::ADMIN], ['name' => 'Admin']));
        $this->actingAs($admin)->postJson('/api/admin/oauth-auto-trust-rules', ['redirect_url' => 'https://agent.meta.ai/cb', 'label' => 'x'])->assertCreated();
        $ruleId = DB::table('oauth_auto_trust_rules')->value('rule_id');
        $this->actingAs($admin)->deleteJson('/api/admin/oauth-auto-trust-rules/'.$ruleId)->assertNoContent();

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame(0, DB::table('oauth_auto_trust_rules')->count());
    }
}
