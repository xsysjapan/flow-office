<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Commands\TrustMcpClient;
use App\Domain\Integration\Commands\UntrustMcpClient;
use App\Domain\Integration\Support\McpDestinationUri;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\McpTrustedClient;
use App\Models\McpTrustedDestination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * 接続先単位の認定の連鎖と判定(docs/changesets/20261227-trusted-destination 受け入れ条件 5〜11・18の前段)。
 * ユースケース(認定・許可・依頼の承認・管理API)から、関係する全文脈(接続先・クライアント・連携・/access/me)の状態まで確かめる。
 */
class McpDestinationChainTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    private const MUSE = 'https://agent.meta.ai/api/hatch/oauth/callback';

    private const MUSE_SECOND = 'https://agent.meta.ai/api/hatch/oauth/second';

    private const SHOW_URL = '/api/users/me/integrations/mcp-link-requests';

    private const CODES_URL = '/api/users/me/integrations/mcp-link-codes';

    private const CERTIFY_URL = '/api/users/me/integrations/mcp-link-requests/certify';

    private const REQUEST_URL = '/api/users/me/integrations/mcp-link-requests/certification-requests';

    private const DESTINATIONS_URL = '/api/admin/mcp-destinations';

    private const WRITE_SCOPES = [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
    }

    private function admin(string $name = '管理 花子'): User
    {
        $admin = User::factory()->create(['name' => $name]);
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));

        return $admin;
    }

    private function employee(): User
    {
        return User::factory()->create(['name' => '一般 太郎']);
    }

    /**
     * 連携の平文トークンで送る要求。同じテストの前の`actingAs()`の利用者を残さない(残るとトークンが無い要求になる)。
     */
    private function tokenRequest(string $plainTextToken): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($plainTextToken);
    }

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->count();
    }

    private function payloadOf(string $eventClass): array
    {
        return json_decode(DB::table('stored_events')->where('event_class', $eventClass)->orderByDesc('id')->value('event_properties'), true);
    }

    /** @param  array<string, mixed>  $claims */
    private function show(User $user, array $claims): array
    {
        return $this->actingAs($user)->getJson(self::SHOW_URL.'?request='.urlencode($this->mcpLinkRequest($claims)))->assertOk()->json('data');
    }

    /** @param  array<string, mixed>  $claims */
    private function authorize(User $user, array $scopes, array $claims)
    {
        return $this->actingAs($user)->postJson(self::CODES_URL, ['request' => $this->mcpLinkRequest($claims), 'scopes' => $scopes]);
    }

    /** 管理者が接続先を直接認定する(管理API)。 */
    private function trustDestination(User $admin, string $uri = self::MUSE, string $policy = 'rotate'): string
    {
        return $this->actingAs($admin)->postJson(self::DESTINATIONS_URL, [
            'redirect_uri' => $uri,
            'label' => 'Muse',
            'refresh_token_policy' => $policy,
        ])->assertCreated()->json('data.destination_id');
    }

    /**
     * MCP連携の行を作る(許可と同じRegisterIntegration)。個人トークンで/access/meを呼ぶための平文トークンも返す。
     *
     * @param  array<int, string>|null  $redirectUris
     */
    private function mcpIntegrationToken(User $user, ?array $redirectUris, string $clientId = 'client-dcr'): string
    {
        return $this->bus()->dispatch(new RegisterIntegration(
            ownerUserId: $user->id,
            clientType: IntegrationClientType::MCP_CLIENT,
            clientName: 'Muse',
            purpose: null,
            scopes: [IntegrationScopeType::ATTENDANCE_SELF_READ],
            registeredByUserId: $user->id,
            operationRoute: 'mcp',
            clientId: $clientId,
            isClientVerified: false,
            claimScopes: [IntegrationScopeType::ATTENDANCE_SELF_READ],
            redirectUris: $redirectUris,
        ))['plainTextToken'];
    }

    // --- 認定の連鎖: クライアント → 接続先 ---

    public function test_certifying_a_client_certifies_each_of_its_redirect_uris_as_destinations_with_the_client_name(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson(self::CERTIFY_URL, [
            'request' => $this->mcpLinkRequest(['client_id' => 'client-1', 'client_name' => 'Claude', 'redirect_host' => 'claude.ai', 'redirect_uris' => [self::MUSE, self::MUSE_SECOND]]),
        ])->assertOk();

        $this->assertSame(1, McpTrustedClient::query()->count());
        $rows = McpTrustedDestination::query()->orderBy('redirect_uri')->get();
        $this->assertSame([self::MUSE, self::MUSE_SECOND], $rows->pluck('redirect_uri')->all());
        $this->assertSame(['Claude', 'Claude'], $rows->pluck('label')->all());
        $this->assertSame(['rotate', 'rotate'], $rows->pluck('refresh_token_policy')->all());
        $this->assertSame($admin->id, $rows->first()->trusted_by_user_id);
        $this->assertSame(2, $this->eventCount('mcp_destination.trusted'));
    }

    public function test_the_destination_chain_is_idempotent_and_does_not_overwrite_an_existing_setting(): void
    {
        $admin = $this->admin();
        $this->trustDestination($admin, self::MUSE, 'reuse');

        $this->actingAs($admin)->postJson(self::CERTIFY_URL, [
            'request' => $this->mcpLinkRequest(['client_id' => 'client-1', 'redirect_uris' => [self::MUSE]]),
        ])->assertOk();
        $this->bus()->dispatch(new TrustMcpClient('client-2', 'Muse', 'agent.meta.ai', $admin->id, redirectUris: [self::MUSE]));

        $this->assertSame(1, McpTrustedDestination::query()->count());
        $this->assertSame('reuse', McpTrustedDestination::query()->value('refresh_token_policy'));
        $this->assertSame(1, $this->eventCount('mcp_destination.trusted'));
    }

    public function test_a_client_trusted_without_recorded_uris_does_not_create_destinations(): void
    {
        // 旧い認定(redirectUrisが無いイベント)は接続先を作らない。
        $this->bus()->dispatch(new TrustMcpClient('client-old', 'Claude', 'claude.ai', $this->admin()->id));

        $this->assertSame(1, McpTrustedClient::query()->count());
        $this->assertSame(0, McpTrustedDestination::query()->count());
        $this->assertNull($this->payloadOf('mcp_client.trusted')['redirectUris']);
    }

    public function test_uncertifying_the_client_keeps_its_destinations_and_their_settings(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(self::CERTIFY_URL, ['request' => $this->mcpLinkRequest(['client_id' => 'client-1', 'redirect_uris' => [self::MUSE]])])->assertOk();

        $this->bus()->dispatch(new UntrustMcpClient('client-1', $admin->id));

        $this->assertSame(0, McpTrustedClient::query()->count());
        $this->assertSame(1, McpTrustedDestination::query()->count());
    }

    public function test_the_approval_of_a_certification_request_also_certifies_the_destinations_of_the_requested_client(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();

        $workflowRequestId = $this->actingAs($employee)->postJson(self::REQUEST_URL, [
            'request' => $this->mcpLinkRequest(['client_id' => 'client-req', 'redirect_uris' => [self::MUSE]]),
            'approver_user_id' => $admin->id,
            'purpose' => '打刻のため',
        ])->assertCreated()->json('data.workflow_request_id');

        // 承認の前は接続先は無い。
        $this->assertSame(0, McpTrustedDestination::query()->count());

        $this->bus()->dispatch(new ApproveWorkflowRequest(workflowRequestId: $workflowRequestId, approvedByUserId: $admin->id));

        $this->assertSame(1, McpTrustedClient::query()->count());
        $destination = McpTrustedDestination::query()->sole();
        $this->assertSame(self::MUSE, $destination->redirect_uri);
        $this->assertSame('rotate', $destination->refresh_token_policy);
        $this->assertSame($admin->id, $destination->trusted_by_user_id);
    }

    // --- 連携の記録 ---

    public function test_the_registration_records_the_signed_redirect_uris_on_the_event_and_the_integration(): void
    {
        $admin = $this->admin();

        $this->authorize($admin, self::WRITE_SCOPES, ['client_id' => 'client-reg', 'verified' => true, 'redirect_uris' => [self::MUSE]])->assertCreated();

        $this->assertSame([self::MUSE], $this->payloadOf('application_integration.registered')['redirectUris']);
        $this->assertSame([self::MUSE], ApplicationIntegration::query()->where('client_id', 'client-reg')->value('redirect_uris'));
    }

    public function test_a_request_without_the_redirect_uri_claim_is_recorded_as_an_empty_list_and_a_malformed_one_is_refused(): void
    {
        $admin = $this->admin();

        $this->authorize($admin, self::WRITE_SCOPES, ['client_id' => 'client-empty', 'verified' => true])->assertCreated();
        $this->assertSame([], ApplicationIntegration::query()->where('client_id', 'client-empty')->value('redirect_uris'));

        $this->actingAs($admin)->getJson(self::SHOW_URL.'?request='.urlencode($this->mcpLinkRequest(['redirect_uris' => 'https://not-a-list.example.test'])))
            ->assertStatus(422);
    }

    // --- 検証済みの判定(許可・許可画面) ---

    public function test_a_new_client_id_whose_uris_all_match_a_trusted_destination_is_verified_and_can_grant_write_scopes_without_certification(): void
    {
        $admin = $this->admin();
        $this->trustDestination($admin);
        $employee = $this->employee();

        // 新しいclient_id(DCRで接続のたびに変わる)でも、接続先が一致すれば検証済み。認定の依頼・操作は出ない。
        $claims = ['client_id' => 'client-dcr-new', 'verified' => false, 'redirect_uris' => [self::MUSE]];
        $shown = $this->show($employee, $claims);
        $this->assertTrue($shown['verified']);
        $this->assertTrue($shown['is_destination_trusted']);
        $this->assertFalse($shown['certified_by_org']);
        $this->assertSame([self::MUSE], $shown['redirect_uris']);
        $this->assertNull($shown['pending_trust_request']);

        $this->authorize($employee, self::WRITE_SCOPES, $claims)->assertCreated();
    }

    /** @return array<string, array{array<int, string>}> */
    public static function nonMatchingUris(): array
    {
        return [
            'one of two uris is untrusted' => [[self::MUSE, 'https://agent.meta.ai/api/other']],
            'host only' => [['https://agent.meta.ai/']],
            'other path on the same host' => [['https://agent.meta.ai/api/hatch/oauth/callback/extra']],
            'trailing slash' => [[self::MUSE.'/']],
            'no uri recorded' => [[]],
        ];
    }

    /** @param  array<int, string>  $uris */
    #[DataProvider('nonMatchingUris')]
    public function test_uris_that_do_not_fully_match_are_not_verified_and_cannot_grant_write_scopes(array $uris): void
    {
        $admin = $this->admin();
        $this->trustDestination($admin);
        $employee = $this->employee();
        $claims = ['client_id' => 'client-partial', 'verified' => false, 'redirect_uris' => $uris];

        $this->assertFalse($this->show($employee, $claims)['verified']);
        $this->authorize($employee, self::WRITE_SCOPES, $claims)->assertStatus(422)->assertJsonValidationErrors('scopes');
    }

    public function test_after_untrusting_the_destination_a_new_authorization_is_refused_the_write_scopes(): void
    {
        $admin = $this->admin();
        $id = $this->trustDestination($admin);
        $claims = ['client_id' => 'client-dcr-2', 'verified' => false, 'redirect_uris' => [self::MUSE]];

        $this->authorize($admin, self::WRITE_SCOPES, $claims)->assertCreated();
        $this->actingAs($admin)->deleteJson(self::DESTINATIONS_URL.'/'.$id)->assertNoContent();

        $this->assertFalse($this->show($this->employee(), $claims)['verified']);
        $this->actingAs($this->employee())->postJson(self::CODES_URL, [
            'request' => $this->mcpLinkRequest($claims),
            'scopes' => self::WRITE_SCOPES,
        ])->assertStatus(422);
    }

    public function test_the_consent_screen_offers_the_certify_action_only_when_the_destination_is_not_trusted(): void
    {
        $admin = $this->admin();
        $claims = ['client_id' => 'client-screen', 'verified' => false, 'redirect_uris' => [self::MUSE]];

        $before = $this->show($admin, $claims);
        $this->assertFalse($before['is_destination_trusted']);
        $this->assertTrue($before['can_certify']);

        $this->trustDestination($admin);
        $this->assertTrue($this->show($admin, $claims)['is_destination_trusted']);
    }

    // --- /access/me のリフレッシュトークンの扱い ---

    public function test_access_me_is_reuse_when_every_uri_is_a_trusted_reuse_destination(): void
    {
        $admin = $this->admin();
        $this->trustDestination($admin, self::MUSE, 'reuse');
        $this->trustDestination($admin, self::MUSE_SECOND, 'reuse');
        $token = $this->mcpIntegrationToken($admin, [self::MUSE, self::MUSE_SECOND]);

        $this->tokenRequest($token)->getJson('/api/access/me')->assertOk()->assertJsonPath('refresh_token_policy', 'reuse');
    }

    public function test_access_me_is_rotate_when_one_of_the_uris_is_untrusted_or_rotate(): void
    {
        $admin = $this->admin();
        $this->trustDestination($admin, self::MUSE, 'reuse');
        $this->trustDestination($admin, self::MUSE_SECOND, 'rotate');

        $this->tokenRequest($this->mcpIntegrationToken($admin, [self::MUSE, self::MUSE_SECOND], 'client-a'))
            ->getJson('/api/access/me')->assertOk()->assertJsonPath('refresh_token_policy', 'rotate');
        $this->tokenRequest($this->mcpIntegrationToken($admin, [self::MUSE, 'https://untrusted.example.test/cb'], 'client-b'))
            ->getJson('/api/access/me')->assertOk()->assertJsonPath('refresh_token_policy', 'rotate');
    }

    public function test_access_me_is_null_when_the_integration_has_no_recorded_uri_or_the_token_is_not_an_mcp_link(): void
    {
        $admin = $this->admin();
        $this->trustDestination($admin, self::MUSE, 'reuse');

        // URLの記録が無い旧い連携(redirectUrisがnull)。
        $this->tokenRequest($this->mcpIntegrationToken($admin, null, 'client-old'))
            ->getJson('/api/access/me')->assertOk()->assertJsonPath('refresh_token_policy', null);

        // MCP連携ではない個人トークン。
        $this->tokenRequest($admin->createToken('personal')->plainTextToken)
            ->getJson('/api/access/me')->assertOk()->assertJsonPath('refresh_token_policy', null);
    }

    public function test_changing_or_removing_the_destination_takes_effect_on_the_next_access_me(): void
    {
        $admin = $this->admin();
        $id = $this->trustDestination($admin, self::MUSE, 'reuse');
        $token = $this->mcpIntegrationToken($admin, [self::MUSE]);

        $this->tokenRequest($token)->getJson('/api/access/me')->assertJsonPath('refresh_token_policy', 'reuse');

        $this->actingAs($admin)->patchJson(self::DESTINATIONS_URL.'/'.$id, ['refresh_token_policy' => 'rotate'])->assertOk();
        $this->tokenRequest($token)->getJson('/api/access/me')->assertJsonPath('refresh_token_policy', 'rotate');

        $this->actingAs($admin)->patchJson(self::DESTINATIONS_URL.'/'.$id, ['refresh_token_policy' => 'reuse'])->assertOk();
        $this->tokenRequest($token)->getJson('/api/access/me')->assertJsonPath('refresh_token_policy', 'reuse');

        $this->actingAs($admin)->deleteJson(self::DESTINATIONS_URL.'/'.$id)->assertNoContent();
        $this->tokenRequest($token)->getJson('/api/access/me')->assertJsonPath('refresh_token_policy', 'rotate');
    }

    public function test_the_destination_key_is_the_same_as_the_url_derived_key(): void
    {
        $admin = $this->admin();
        $id = $this->trustDestination($admin, self::MUSE);

        $this->assertSame(McpDestinationUri::destinationId(self::MUSE), $id);
        $this->assertTrue(McpTrustedDestination::query()->whereKey($id)->exists());
    }
}
