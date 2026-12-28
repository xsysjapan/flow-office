<?php

namespace Tests\Feature\Integration;

use App\Domain\Integration\Aggregates\OAuthAutoTrustRuleAggregate;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Services\AggregateWriter;
use App\Domain\Integration\Support\OAuthClientTrustBasis;
use App\Domain\Integration\Support\OAuthRedirectUrl;
use App\Models\IntegrationScopeType;
use App\Models\OAuthClientState;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * 同時に起きる操作の取りこぼし・二重記録・500を防ぐ(docs/changesets/20261227-oauth-client-trust 受け入れ条件16)。
 * SQLiteでは本物の競合を起こせないため、「読んだ集約が、保存の前に別の操作で古くなる」状況を、`AggregateWriter::retrieve`を差し替えて
 * 注入する(保存は`CouldNotPersistAggregate`で失敗し、読み直して再実行される)。本物の同時実行(MySQL)は未確認。
 */
class OAuthClientConcurrencyTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    private const URL = 'https://agent.meta.ai/api/hatch/oauth/callback';

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Cache::flush();
        $this->configureMcpLink();
    }

    /**
     * 最初の読み取りだけ、`$competing`の実行より前に読んだ(=古い)集約を返す書き手を差し込む。
     *
     * @param  callable(): void  $competing
     */
    private function injectStaleFirstRead(callable $competing): object
    {
        $writer = new class extends AggregateWriter
        {
            public int $reads = 0;

            /** @var callable */
            public $competing;

            protected function retrieve(string $aggregateClass, string $uuid): AggregateRoot
            {
                $aggregate = parent::retrieve($aggregateClass, $uuid);
                if ($this->reads++ === 0) {
                    ($this->competing)();
                }

                return $aggregate;
            }
        };
        $writer->competing = $competing;
        $this->app->instance(AggregateWriter::class, $writer);

        return $writer;
    }

    private function user(): User
    {
        $user = User::factory()->create(['name' => '一般 太郎']);
        $this->assignRole($user, Role::query()->firstOrCreate(['code' => Role::EMPLOYEE], ['name' => 'Employee', 'is_system' => true, 'status' => 'active']));

        return $user;
    }

    private function events(string $class, string $aggregate): int
    {
        return DB::table('stored_events')->where('event_class', $class)->where('aggregate_uuid', $aggregate)->count();
    }

    private function recordAsTrustedByRule(): void
    {
        OAuthClientAggregate::retrieve('client-1')
            ->record('Claude', [self::URL], true, OAuthClientTrustBasis::RULE, [], [['redirect_url' => self::URL, 'label' => 'ルール']], 'reuse')
            ->persist();
    }

    public function test_two_first_authorizations_of_the_same_client_record_it_once_and_the_first_state_wins(): void
    {
        $user = $this->user();
        $writer = $this->injectStaleFirstRead(fn () => $this->recordAsTrustedByRule());

        $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(['verified' => false, 'redirect_uris' => [self::URL]]),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertCreated();

        $this->assertGreaterThanOrEqual(2, $writer->reads, '古い集約で失敗し、読み直して再実行した');
        $this->assertSame(1, $this->events('oauth_client.recorded', 'client-1'));
        $state = OAuthClientState::query()->findOrFail('client-1');
        $this->assertTrue($state->trusted, '先に記録した側の状態が残る');
        $this->assertSame('reuse', $state->refresh_token_policy);
    }

    public function test_an_authorization_racing_with_a_manual_trust_keeps_the_trust(): void
    {
        $user = $this->user();
        $writer = $this->injectStaleFirstRead(function () use ($user) {
            // 別の操作が、同じクライアントを先に信頼する(記録も含む)。
            OAuthClientAggregate::retrieve('client-1')
                ->record('Claude', [self::URL], false, OAuthClientTrustBasis::NONE, [], [], 'rotate')
                ->trust($user->id, '一般 太郎')
                ->persist();
        });

        $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(['verified' => false, 'redirect_uris' => [self::URL]]),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertCreated();

        $this->assertGreaterThanOrEqual(2, $writer->reads);
        $this->assertSame(1, $this->events('oauth_client.recorded', 'client-1'));
        $this->assertSame(1, $this->events('oauth_client.trusted', 'client-1'));
        $this->assertTrue(OAuthClientState::query()->findOrFail('client-1')->trusted);
    }

    public function test_a_trust_racing_with_a_refresh_policy_change_applies_both(): void
    {
        $user = $this->user();
        OAuthClientAggregate::retrieve('client-1')->record('Claude', [self::URL], false, OAuthClientTrustBasis::NONE, [], [], 'rotate')->persist();
        $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(['verified' => false, 'redirect_uris' => [self::URL]]),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertCreated();
        $writer = $this->injectStaleFirstRead(function () use ($user) {
            OAuthClientAggregate::retrieve('client-1')->changeRefreshTokenPolicy('reuse', $user->id, '別の操作')->persist();
        });

        $this->actingAs($user)->postJson('/api/oauth-clients/client-1/trust')->assertOk()
            ->assertJsonPath('data.trusted', true)->assertJsonPath('data.refresh_token_policy', 'reuse');

        $this->assertGreaterThanOrEqual(2, $writer->reads);
        $this->assertSame(1, $this->events('oauth_client.trusted', 'client-1'));
        $this->assertSame(1, $this->events('oauth_client.refresh_policy_changed', 'client-1'));
    }

    public function test_two_new_clients_with_the_same_url_create_one_rule(): void
    {
        $user = $this->user();
        $ruleId = OAuthRedirectUrl::ruleId(self::URL);
        $writer = $this->injectStaleFirstRead(function () use ($ruleId) {
            OAuthAutoTrustRuleAggregate::retrieve($ruleId)->registerIfAbsent(self::URL, 'Claude', 'other-client')->persist();
        });

        $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(['verified' => false, 'redirect_uris' => [self::URL]]),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertCreated();

        $this->assertGreaterThanOrEqual(2, $writer->reads);
        $this->assertSame(1, $this->events('oauth_auto_trust_rule.registered', $ruleId));
    }
}
