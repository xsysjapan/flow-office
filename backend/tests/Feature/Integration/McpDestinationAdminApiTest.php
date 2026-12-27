<?php

namespace Tests\Feature\Integration;

use App\Domain\Integration\Support\McpDestinationUri;
use App\Models\McpTrustedDestination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * 管理API `/admin/mcp-destinations`(docs/changesets/20261227-trusted-destination 受け入れ条件 1〜4・15)。
 * 応答の形は frontend と合意済み(変えない): 一覧 `{data:[...]}`、認定 201(新規)/200(認定済み)、PATCH 200、DELETE 204。
 */
class McpDestinationAdminApiTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    private const BASE = '/api/admin/mcp-destinations';

    private const MUSE = 'https://agent.meta.ai/api/hatch/oauth/callback';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['name' => '管理 花子']);
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));

        return $admin;
    }

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->count();
    }

    public function test_an_admin_trusts_a_destination_and_gets_201_with_the_response_shape(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->postJson(self::BASE, [
            'redirect_uri' => self::MUSE,
            'label' => 'Muse',
            'refresh_token_policy' => 'reuse',
        ])->assertCreated();

        $response->assertJsonStructure(['data' => [
            'destination_id', 'redirect_uri', 'label', 'refresh_token_policy', 'trusted_by_user_id', 'trusted_by_user_name', 'trusted_at',
        ]]);
        $this->assertSame(McpDestinationUri::destinationId(self::MUSE), $response->json('data.destination_id'));
        $this->assertSame(self::MUSE, $response->json('data.redirect_uri'));
        $this->assertSame('Muse', $response->json('data.label'));
        $this->assertSame('reuse', $response->json('data.refresh_token_policy'));
        $this->assertSame($admin->id, $response->json('data.trusted_by_user_id'));
        $this->assertSame('管理 花子', $response->json('data.trusted_by_user_name'));
        $this->assertNotNull($response->json('data.trusted_at'));
        $this->assertSame(1, $this->eventCount('mcp_destination.trusted'));
    }

    public function test_the_default_policy_is_rotate(): void
    {
        $this->actingAs($this->admin())->postJson(self::BASE, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])
            ->assertCreated()->assertJsonPath('data.refresh_token_policy', 'rotate');
    }

    public function test_trusting_the_same_url_again_returns_200_and_keeps_the_settings_and_records_nothing(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => self::MUSE, 'label' => 'Muse', 'refresh_token_policy' => 'reuse'])->assertCreated();

        $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => ' HTTPS://Agent.meta.ai/api/hatch/oauth/callback ', 'label' => '別名', 'refresh_token_policy' => 'rotate'])
            ->assertOk()
            ->assertJsonPath('data.label', 'Muse')
            ->assertJsonPath('data.refresh_token_policy', 'reuse');

        $this->assertSame(1, $this->eventCount('mcp_destination.trusted'));
        $this->assertSame(1, McpTrustedDestination::query()->count());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function refusedUrls(): array
    {
        return [
            'query' => [['redirect_uri' => 'https://agent.meta.ai/api/hatch/oauth/callback?x=1']],
            'fragment' => [['redirect_uri' => 'https://agent.meta.ai/callback#x']],
            'wildcard' => [['redirect_uri' => 'https://*.meta.ai/callback']],
            'plain http' => [['redirect_uri' => 'http://agent.meta.ai/callback']],
            'over 2048 characters' => [['redirect_uri' => 'https://example.test/'.str_repeat('a', 2040)]],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function test_a_url_outside_the_rules_is_refused_with_422_and_nothing_is_recorded(array $body): void
    {
        $response = $this->actingAs($this->admin())->postJson(self::BASE, $body + ['label' => 'Muse']);

        $response->assertStatus(422);
        $this->assertSame(0, $this->eventCount('mcp_destination.trusted'));
    }

    public function test_the_label_is_required_and_the_policy_must_be_rotate_or_reuse(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => self::MUSE])->assertStatus(422)->assertJsonValidationErrors(['label']);
        $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => self::MUSE, 'label' => 'Muse', 'refresh_token_policy' => 'never'])
            ->assertStatus(422)->assertJsonValidationErrors(['refresh_token_policy']);
        $this->assertSame(0, $this->eventCount('mcp_destination.trusted'));
    }

    public function test_the_list_is_ordered_by_trusted_time_oldest_first(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => 'https://first.example.test/cb', 'label' => 'First'])->assertCreated();
        $this->travel(1)->minute();
        $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => 'https://second.example.test/cb', 'label' => 'Second'])->assertCreated();

        $this->actingAs($admin)->getJson(self::BASE)->assertOk()
            ->assertJsonPath('data.0.label', 'First')
            ->assertJsonPath('data.1.label', 'Second')
            ->assertJsonCount(2, 'data');
    }

    public function test_patching_changes_the_policy_and_the_same_value_records_nothing(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated()->json('data.destination_id');

        $this->actingAs($admin)->patchJson(self::BASE.'/'.$id, ['refresh_token_policy' => 'rotate'])->assertOk()->assertJsonPath('data.refresh_token_policy', 'rotate');
        $this->assertSame(0, $this->eventCount('mcp_destination.refresh_policy_changed'));

        $this->actingAs($admin)->patchJson(self::BASE.'/'.$id, ['refresh_token_policy' => 'reuse'])->assertOk()->assertJsonPath('data.refresh_token_policy', 'reuse');
        $this->assertSame(1, $this->eventCount('mcp_destination.refresh_policy_changed'));
    }

    public function test_patching_an_untrusted_destination_is_refused_with_422(): void
    {
        $this->actingAs($this->admin())->patchJson(self::BASE.'/'.McpDestinationUri::destinationId(self::MUSE), ['refresh_token_policy' => 'reuse'])
            ->assertStatus(422);
        $this->assertSame(0, $this->eventCount('mcp_destination.refresh_policy_changed'));
    }

    public function test_patching_with_an_invalid_policy_is_refused_with_422(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated()->json('data.destination_id');

        $this->actingAs($admin)->patchJson(self::BASE.'/'.$id, ['refresh_token_policy' => 'always'])
            ->assertStatus(422)->assertJsonValidationErrors(['refresh_token_policy']);
    }

    public function test_deleting_untrusts_the_destination_and_an_untrusted_one_is_204_too(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated()->json('data.destination_id');

        $this->actingAs($admin)->deleteJson(self::BASE.'/'.$id)->assertNoContent();
        $this->assertSame(0, McpTrustedDestination::query()->count());
        $this->assertSame(1, $this->eventCount('mcp_destination.untrusted'));

        $this->actingAs($admin)->deleteJson(self::BASE.'/'.$id)->assertNoContent();
        $this->assertSame(1, $this->eventCount('mcp_destination.untrusted'));
    }

    public function test_employees_without_the_trust_permission_are_refused_with_403_on_every_endpoint(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(self::BASE, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated()->json('data.destination_id');
        $employee = User::factory()->create();

        $this->actingAs($employee)->getJson(self::BASE)->assertForbidden();
        $this->actingAs($employee)->postJson(self::BASE, ['redirect_uri' => 'https://other.example.test/cb', 'label' => 'Other'])->assertForbidden();
        $this->actingAs($employee)->patchJson(self::BASE.'/'.$id, ['refresh_token_policy' => 'reuse'])->assertForbidden();
        $this->actingAs($employee)->deleteJson(self::BASE.'/'.$id)->assertForbidden();

        $this->assertSame(1, McpTrustedDestination::query()->count());
        $this->assertSame(0, $this->eventCount('mcp_destination.refresh_policy_changed'));
    }
}
