<?php

namespace Tests\Unit\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\ChangeMcpDestinationRefreshPolicy;
use App\Domain\Integration\Commands\TrustMcpClient;
use App\Domain\Integration\Commands\TrustMcpDestination;
use App\Domain\Integration\Commands\UntrustMcpDestination;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Domain\Integration\Services\RefreshTokenPolicyResolver;
use App\Domain\Integration\Support\McpDestinationUri;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 検証済みの判定の接続先の式(docs/changesets/20261227-trusted-destination 決定5)と、
 * リフレッシュトークンの扱いの導出(決定10)の真理値表。
 */
class McpClientTrustPolicyDestinationTest extends TestCase
{
    use RefreshDatabase;

    private const MUSE = 'https://agent.meta.ai/api/hatch/oauth/callback';

    private const OTHER = 'https://agent.meta.ai/api/other/callback';

    private McpClientTrustPolicy $policy;

    private RefreshTokenPolicyResolver $resolver;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = app(McpClientTrustPolicy::class);
        $this->resolver = app(RefreshTokenPolicyResolver::class);
        $this->admin = User::factory()->create();
        $this->assignRole($this->admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));
    }

    private function trustDestination(string $uri, string $policy = 'rotate'): void
    {
        app(CommandBus::class)->dispatch(new TrustMcpDestination($uri, 'Muse', $policy, $this->admin->id));
    }

    /** @param  array<int, string>|null  $uris */
    private function claims(bool $mcpVerified = false, ?array $uris = [self::MUSE], string $clientId = 'client-new'): array
    {
        return array_filter(['client_id' => $clientId, 'verified' => $mcpVerified, 'redirect_uris' => $uris], fn ($v) => $v !== null);
    }

    public function test_all_uris_matching_a_trusted_destination_make_the_client_verified(): void
    {
        $this->trustDestination(self::MUSE);

        $this->assertTrue($this->policy->isVerified($this->claims()));
        $this->assertTrue($this->policy->isDestinationTrusted([self::MUSE]));
    }

    public function test_a_client_with_one_untrusted_uri_among_the_trusted_ones_is_not_verified(): void
    {
        $this->trustDestination(self::MUSE);

        $this->assertFalse($this->policy->isVerified($this->claims(false, [self::MUSE, self::OTHER])));
    }

    public function test_the_same_host_with_another_path_is_not_a_match(): void
    {
        $this->trustDestination(self::MUSE);

        $this->assertFalse($this->policy->isVerified($this->claims(false, ['https://agent.meta.ai/api/hatch/oauth/callback2'])));
        $this->assertFalse($this->policy->isVerified($this->claims(false, ['https://agent.meta.ai/api/hatch'])));
    }

    public function test_a_trailing_slash_is_not_a_match(): void
    {
        $this->trustDestination(self::MUSE);

        $this->assertFalse($this->policy->isVerified($this->claims(false, [self::MUSE.'/'])));
    }

    public function test_an_empty_or_missing_redirect_uri_list_is_not_a_match(): void
    {
        $this->trustDestination(self::MUSE);

        $this->assertFalse($this->policy->isVerified($this->claims(false, [])));
        $this->assertFalse($this->policy->isVerified($this->claims(false, null)));
    }

    public function test_a_uri_with_a_query_never_matches_even_if_the_path_is_trusted(): void
    {
        $this->trustDestination(self::MUSE);

        $this->assertFalse($this->policy->isVerified($this->claims(false, [self::MUSE.'?x=1'])));
    }

    public function test_mcp_verified_and_client_certification_still_verify_the_client(): void
    {
        $this->assertTrue($this->policy->isVerified($this->claims(true, [])));

        app(CommandBus::class)->dispatch(new TrustMcpClient('client-certified', 'Claude', 'claude.ai', $this->admin->id));
        $this->assertTrue($this->policy->isVerified($this->claims(false, [], 'client-certified')));
    }

    public function test_an_untrusted_destination_after_untrusting_no_longer_verifies(): void
    {
        $this->trustDestination(self::MUSE);
        app(CommandBus::class)->dispatch(new UntrustMcpDestination(
            McpDestinationUri::destinationId(self::MUSE),
            $this->admin->id,
        ));

        $this->assertFalse($this->policy->isVerified($this->claims()));
    }

    public function test_the_refresh_policy_is_null_without_a_recorded_uri(): void
    {
        $this->assertNull($this->resolver->resolve(null));
        $this->assertNull($this->resolver->resolve([]));
    }

    public function test_the_refresh_policy_is_reuse_only_when_every_uri_is_a_trusted_reuse_destination(): void
    {
        $this->trustDestination(self::MUSE, 'reuse');
        $this->trustDestination(self::OTHER, 'reuse');

        $this->assertSame('reuse', $this->resolver->resolve([self::MUSE]));
        $this->assertSame('reuse', $this->resolver->resolve([self::MUSE, self::OTHER]));
    }

    public function test_the_refresh_policy_is_rotate_when_any_uri_is_untrusted_or_rotate(): void
    {
        $this->trustDestination(self::MUSE, 'reuse');
        $this->trustDestination(self::OTHER, 'rotate');

        $this->assertSame('rotate', $this->resolver->resolve([self::MUSE, self::OTHER]));
        $this->assertSame('rotate', $this->resolver->resolve([self::MUSE, 'https://unknown.example.test/cb']));
        $this->assertSame('rotate', $this->resolver->resolve(['https://unknown.example.test/cb']));
    }

    public function test_changing_the_policy_takes_effect_in_the_next_derivation(): void
    {
        $this->trustDestination(self::MUSE, 'reuse');
        $this->assertSame('reuse', $this->resolver->resolve([self::MUSE]));

        app(CommandBus::class)->dispatch(new ChangeMcpDestinationRefreshPolicy(
            McpDestinationUri::destinationId(self::MUSE),
            'rotate',
            $this->admin->id,
        ));

        $this->assertSame('rotate', $this->resolver->resolve([self::MUSE]));
    }
}
