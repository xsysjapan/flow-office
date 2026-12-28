<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Aggregates\ApplicationIntegrationAggregate;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Support\ApplicationClientState;
use App\Domain\Integration\Services\IntegrationScopeChangePolicy;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 許可する操作(スコープ)の変更の判定(changesets/20261220-integration-scope-edit 決定3・9・10)。
 */
class IntegrationScopeChangePolicyTest extends TestCase
{
    use RefreshDatabase;

    private const PROFILE = IntegrationScopeType::PROFILE_SELF_READ;

    private const READ = IntegrationScopeType::ATTENDANCE_SELF_READ;

    private const CLOCK = IntegrationScopeType::ATTENDANCE_SELF_CLOCK;

    private IntegrationScopeChangePolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = app(IntegrationScopeChangePolicy::class);
    }

    private function employee(): User
    {
        $user = User::factory()->create();
        $this->assignRole($user, Role::query()->firstOrCreate(['code' => Role::EMPLOYEE], ['name' => 'Employee', 'is_system' => true, 'status' => 'active']));

        return $user;
    }

    /**
     * @param  array<int, string>|null  $claimScopes
     */
    private function mcp(User $owner, array $scopes, ?bool $verified, ?array $claimScopes, ?string $clientId = 'client-1'): ApplicationIntegrationAggregate
    {
        $uuid = (string) Str::uuid();
        ApplicationIntegrationAggregate::retrieve($uuid)->register(
            ownerType: 'personal',
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::MCP_CLIENT,
            clientName: 'Claude',
            purpose: null,
            personalAccessTokenId: $owner->createToken("連携")->accessToken->id,
            scopes: $scopes,
            registeredByUserId: $owner->id,
            operationRoute: 'mcp',
            clientId: $clientId,
            preRegistered: $verified,
            claimScopes: $claimScopes,
        )->persist();

        return ApplicationIntegrationAggregate::retrieve($uuid);
    }

    private function personal(User $owner, array $scopes): ApplicationIntegrationAggregate
    {
        $uuid = (string) Str::uuid();
        ApplicationIntegrationAggregate::retrieve($uuid)->register(
            ownerType: 'personal',
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::API_CLIENT,
            clientName: 'API',
            purpose: null,
            personalAccessTokenId: $owner->createToken("連携")->accessToken->id,
            scopes: $scopes,
            registeredByUserId: $owner->id,
        )->persist();

        return ApplicationIntegrationAggregate::retrieve($uuid);
    }

    public function test_shrinking_is_always_allowed_even_for_an_unverified_legacy_mcp_client(): void
    {
        $owner = $this->employee();
        $integration = $this->mcp($owner, [self::PROFILE, self::CLOCK, self::READ], verified: false, claimScopes: null, clientId: null);

        $this->assertSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::READ]));
        $this->assertSame([], $this->policy->violations($integration, $owner, [self::PROFILE]));
    }

    public function test_personal_token_expansion_only_checks_enumerated_scopes(): void
    {
        $owner = $this->employee();
        $integration = $this->personal($owner, [self::PROFILE]);

        $this->assertSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::CLOCK]));
        $this->assertNotSame([], $this->policy->violations($integration, $owner, [self::PROFILE, 'admin:everything']));
    }

    public function test_a_stopped_integration_cannot_be_changed(): void
    {
        $owner = $this->employee();
        $uuid = (string) Str::uuid();
        ApplicationIntegrationAggregate::retrieve($uuid)->register(
            ownerType: 'personal', ownerUserId: $owner->id, clientType: IntegrationClientType::API_CLIENT,
            clientName: 'API', purpose: null, personalAccessTokenId: $owner->createToken("連携")->accessToken->id, scopes: [self::PROFILE], registeredByUserId: $owner->id,
        )->revoke($owner->id, IntegrationRevocationReason::USER)->persist();
        $integration = ApplicationIntegrationAggregate::retrieve($uuid);

        $this->assertSame(['停止済みの連携は変更できません。'], $this->policy->violations($integration, $owner, [self::PROFILE]));
    }

    public function test_mcp_expansion_must_stay_within_the_claimed_scopes(): void
    {
        $owner = $this->employee();
        $integration = $this->mcp($owner, [self::PROFILE], verified: true, claimScopes: [self::PROFILE, self::READ]);

        $this->assertSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::READ]));
        $violations = $this->policy->violations($integration, $owner, [self::PROFILE, self::CLOCK]);
        $this->assertCount(1, $violations);
        $this->assertStringContainsString(self::CLOCK, $violations[0]);
    }

    public function test_legacy_mcp_link_without_claim_scopes_cannot_be_expanded_but_can_be_shrunk(): void
    {
        $owner = $this->employee();
        $integration = $this->mcp($owner, [self::PROFILE, self::READ], verified: true, claimScopes: null);

        $this->assertNotSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::READ, self::CLOCK]));
        $this->assertSame([], $this->policy->violations($integration, $owner, [self::PROFILE]));
    }

    public function test_an_untrusted_mcp_client_cannot_expand_write_scopes_but_can_expand_read_scopes(): void
    {
        $owner = $this->employee();
        $integration = $this->mcp($owner, [self::PROFILE], verified: false, claimScopes: [self::PROFILE, self::READ, self::CLOCK]);

        $this->assertSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::READ]));
        $this->assertNotSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::CLOCK]));
    }

    public function test_a_trusted_oauth_client_can_expand_write_scopes_and_untrusting_or_blocking_stops_it(): void
    {
        $owner = $this->employee();
        // 連携の登録(Reactor)がOAuth2クライアントを未信頼で記録する。そのあと、信頼する。
        $integration = $this->mcp($owner, [self::PROFILE], verified: false, claimScopes: [self::PROFILE, self::CLOCK], clientId: 'client-9');
        $this->assertNotSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::CLOCK]));

        OAuthClientAggregate::retrieve('client-9')->trust($owner->id, '一般')->persist();
        $this->assertSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::CLOCK]));

        OAuthClientAggregate::retrieve('client-9')->block($owner->id, '管理')->persist();
        $this->assertNotSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::CLOCK]));
        $this->assertNotSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::READ]), 'ブロック中は読み取りも拡大できない');

        OAuthClientAggregate::retrieve('client-9')->unblock($owner->id, '管理')->untrust($owner->id, '一般')->persist();
        $this->assertNotSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::CLOCK]));
    }

    public function test_expansion_checks_the_owners_own_feature_and_permission(): void
    {
        // 役割の無い所有者は、勤怠の打刻(Feature・Permission)を拡大できない。
        $owner = User::factory()->create();
        $integration = $this->mcp($owner, [self::PROFILE], verified: true, claimScopes: [self::PROFILE, self::CLOCK]);

        $this->assertNotSame([], $this->policy->violations($integration, $owner, [self::PROFILE, self::CLOCK]));
    }

    public function test_a_missing_owner_blocks_mcp_expansion(): void
    {
        $owner = $this->employee();
        $integration = $this->mcp($owner, [self::PROFILE], verified: true, claimScopes: [self::PROFILE, self::READ]);

        $this->assertNotSame([], $this->policy->violations($integration, null, [self::PROFILE, self::READ]));
    }

    public function test_an_administrator_who_is_not_the_owner_may_only_shrink(): void
    {
        $previous = [self::PROFILE, self::READ, self::CLOCK];

        $this->policy->assertActorMayChange($previous, [self::PROFILE, self::READ], actorIsOwner: false);
        $this->expectException(AuthorizationException::class);
        $this->policy->assertActorMayChange($previous, [self::PROFILE, self::READ, IntegrationScopeType::LEAVE_SELF_READ], actorIsOwner: false);
    }

    public function test_the_owner_may_expand_and_shrink(): void
    {
        $this->policy->assertActorMayChange([self::PROFILE], [self::PROFILE, self::READ], actorIsOwner: true);
        $this->assertTrue(true);
    }

    private function state(bool $trusted, bool $blocked): ApplicationClientState
    {
        return new ApplicationClientState('c', 'C', [], true, $trusted, $trusted ? 'manual' : 'none', [], $blocked, 'rotate');
    }

    public function test_write_scopes_are_grantable_only_for_trusted_unblocked_mcp_clients(): void
    {
        $this->assertTrue($this->policy->clientMayGrantWrite(IntegrationClientType::API_CLIENT, null));
        $this->assertTrue($this->policy->clientMayGrantWrite(IntegrationClientType::MCP_CLIENT, $this->state(true, false)));
        $this->assertFalse($this->policy->clientMayGrantWrite(IntegrationClientType::MCP_CLIENT, $this->state(false, false)));
        $this->assertFalse($this->policy->clientMayGrantWrite(IntegrationClientType::MCP_CLIENT, $this->state(true, true)));
        $this->assertFalse($this->policy->clientMayGrantWrite(IntegrationClientType::MCP_CLIENT, null));
    }
}
