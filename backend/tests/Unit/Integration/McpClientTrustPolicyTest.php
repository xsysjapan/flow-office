<?php

namespace Tests\Unit\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\TrustMcpClient;
use App\Domain\Integration\Commands\UntrustMcpClient;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 検証済みの判定(McpClientTrustPolicy::isVerified)の真理値表(mcpの印 × 認定 × 解除済み)。
 * docs/changesets/20261220-trusted-mcp-clients 決定1・決定7。
 */
class McpClientTrustPolicyTest extends TestCase
{
    use RefreshDatabase;

    private McpClientTrustPolicy $policy;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = app(McpClientTrustPolicy::class);
        $this->admin = User::factory()->create();
        $this->assignRole($this->admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));
    }

    /** @return array<string, mixed> */
    private function claims(bool $mcpVerified, string $clientId = 'client-1'): array
    {
        return ['client_id' => $clientId, 'verified' => $mcpVerified];
    }

    private function trust(string $clientId = 'client-1'): void
    {
        app(CommandBus::class)->dispatch(new TrustMcpClient($clientId, 'Claude', 'claude.ai', $this->admin->id));
    }

    private function untrust(string $clientId = 'client-1'): void
    {
        app(CommandBus::class)->dispatch(new UntrustMcpClient($clientId, $this->admin->id));
    }

    public function test_mcp_unverified_and_never_certified_is_not_verified(): void
    {
        $this->assertFalse($this->policy->isVerified($this->claims(false)));
    }

    public function test_mcp_verified_is_verified_even_without_certification(): void
    {
        $this->assertTrue($this->policy->isVerified($this->claims(true)));
    }

    public function test_certified_by_the_organization_is_verified_even_when_mcp_says_unverified(): void
    {
        $this->trust();

        $this->assertTrue($this->policy->isVerified($this->claims(false)));
        $this->assertTrue($this->policy->isCertified('client-1'));
    }

    public function test_certified_and_mcp_verified_is_verified(): void
    {
        $this->trust();

        $this->assertTrue($this->policy->isVerified($this->claims(true)));
    }

    public function test_after_the_certification_is_removed_an_unverified_client_is_not_verified_again(): void
    {
        $this->trust();
        $this->untrust();

        $this->assertFalse($this->policy->isVerified($this->claims(false)));
        $this->assertFalse($this->policy->isCertified('client-1'));
    }

    public function test_after_the_certification_is_removed_a_verified_mcp_client_stays_verified(): void
    {
        $this->trust();
        $this->untrust();

        $this->assertTrue($this->policy->isVerified($this->claims(true)));
    }

    public function test_certifying_another_client_does_not_verify_this_one(): void
    {
        $this->trust('client-2');

        $this->assertFalse($this->policy->isVerified($this->claims(false, 'client-1')));
        $this->assertTrue($this->policy->isVerified($this->claims(false, 'client-2')));
    }

    public function test_recertifying_after_removal_makes_it_verified_again(): void
    {
        $this->trust();
        $this->untrust();
        $this->trust();

        $this->assertTrue($this->policy->isVerified($this->claims(false)));
    }
}
