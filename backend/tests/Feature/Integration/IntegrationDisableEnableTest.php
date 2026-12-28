<?php

namespace Tests\Feature\Integration;

use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * 連携の無効化・有効化・削除(changeset 20261224-integration-disable-enable-delete)のAPIと、無効化中の連携トークンの拒否。
 * 無効化はトークンを残し、有効化すれば同じトークンでそのまま使える。削除(revoke)は一覧から消え、トークンも消える。
 */
class IntegrationDisableEnableTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 本人の連携を1つ登録し、IDとトークンを返す。
     *
     * @return array{0: string, 1: string}
     */
    private function registerFor(User $owner, string $name = '連携'): array
    {
        $response = $this->asOwner($owner)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::API_CLIENT,
            'client_name' => $name,
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertCreated();

        return [$response->json('integration.id'), $response->json('token')];
    }

    /** 通常のログイン(セッション)として呼ぶ。Bearerヘッダーは残さない。 */
    private function asOwner(User $owner): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($owner);
    }

    /** 連携トークン(Bearer)で呼ぶ。 */
    private function withBearer(string $token): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function tokenRowIdOf(string $integrationId): int
    {
        return (int) ApplicationIntegration::query()->findOrFail($integrationId)->personal_access_token_id;
    }

    private function eventCount(string $eventClass, string $integrationId): int
    {
        return DB::table('stored_events')
            ->where('event_class', $eventClass)
            ->where('aggregate_uuid', $integrationId)
            ->count();
    }

    /**
     * @return array<int, string>
     */
    private function listedIds(User $owner): array
    {
        return collect($this->asOwner($owner)->getJson('/api/users/me/integrations')->assertOk()->json())
            ->pluck('id')
            ->all();
    }

    public function test_disabling_keeps_the_token_and_marks_the_integration_disabled(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);
        $tokenRowId = $this->tokenRowIdOf($id);

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('status', 'disabled');

        $row = ApplicationIntegration::query()->findOrFail($id);
        $this->assertSame('disabled', $row->status);
        $this->assertNull($row->revoked_reason);
        // 無効化ではトークンを削除しない(有効化で同じトークンのまま戻せる)。
        $this->assertTrue(PersonalAccessToken::query()->whereKey($tokenRowId)->exists());
    }

    public function test_a_disabled_integration_token_is_rejected_with_403_integration_disabled(): void
    {
        $owner = User::factory()->create();
        [$id, $token] = $this->registerFor($owner);
        $this->withBearer($token)->getJson('/api/access/me')->assertOk();

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk();

        $this->withBearer($token)->getJson('/api/access/me')
            ->assertForbidden()
            ->assertExactJson([
                'message' => 'この連携は無効化されています。',
                'error_code' => 'integration_disabled',
                'refresh_token_policy' => null,
            ]);
    }

    public function test_enabling_lets_the_same_token_be_used_again(): void
    {
        $owner = User::factory()->create();
        [$id, $token] = $this->registerFor($owner);

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk();
        $this->withBearer($token)->getJson('/api/access/me')->assertForbidden();

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/enable")
            ->assertOk()
            ->assertJsonPath('status', 'active');

        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($id)->status);
        $this->withBearer($token)->getJson('/api/access/me')->assertOk();
    }

    public function test_disabling_and_enabling_are_idempotent_and_record_one_event_per_change(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk()->assertJsonPath('status', 'disabled');
        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk()->assertJsonPath('status', 'disabled');
        $this->assertSame(1, $this->eventCount('application_integration.disabled', $id));

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/enable")->assertOk()->assertJsonPath('status', 'active');
        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/enable")->assertOk()->assertJsonPath('status', 'active');
        $this->assertSame(1, $this->eventCount('application_integration.enabled', $id));
    }

    public function test_a_disabled_integration_stays_in_the_list_with_status_disabled(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner, '無効化する');
        [$activeId] = $this->registerFor($owner, '有効のまま');

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk();

        $listed = collect($this->asOwner($owner)->getJson('/api/users/me/integrations')->assertOk()->json())->keyBy('id');
        $this->assertSame('disabled', $listed[$id]['status']);
        $this->assertSame('active', $listed[$activeId]['status']);
    }

    public function test_deleting_a_disabled_integration_removes_it_from_the_list_and_deletes_the_token(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);
        $tokenRowId = $this->tokenRowIdOf($id);
        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk();

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/revoke")
            ->assertOk()
            ->assertJsonPath('status', 'revoked');

        $this->assertNotContains($id, $this->listedIds($owner));
        $this->assertFalse(PersonalAccessToken::query()->whereKey($tokenRowId)->exists());
        $this->assertSame(IntegrationRevocationReason::USER, ApplicationIntegration::query()->findOrFail($id)->revoked_reason);
    }

    public function test_deleting_an_active_integration_removes_it_from_the_list(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/revoke")->assertOk();

        $this->assertNotContains($id, $this->listedIds($owner));
    }

    public function test_disabling_or_enabling_a_deleted_integration_is_rejected_with_422(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);
        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/revoke")->assertOk();

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertUnprocessable();
        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/enable")->assertUnprocessable();

        $row = ApplicationIntegration::query()->findOrFail($id);
        $this->assertSame('revoked', $row->status);
        $this->assertSame(0, $this->eventCount('application_integration.disabled', $id));
        $this->assertSame(0, $this->eventCount('application_integration.enabled', $id));
    }

    public function test_another_users_integration_cannot_be_disabled_or_enabled(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        [$id] = $this->registerFor($owner);

        $this->asOwner($other)->postJson("/api/users/me/integrations/{$id}/disable")->assertForbidden();
        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($id)->status);

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk();
        $this->asOwner($other)->postJson("/api/users/me/integrations/{$id}/enable")->assertForbidden();
        $this->assertSame('disabled', ApplicationIntegration::query()->findOrFail($id)->status);
    }

    public function test_reissuing_a_token_or_changing_scopes_of_a_disabled_integration_is_rejected_with_422(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);
        $tokenRowId = $this->tokenRowIdOf($id);
        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk();

        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/reissue")->assertUnprocessable();
        // 変更が無い場合でも、無効化中は拒否する(成功扱いにしない)。
        $this->asOwner($owner)->patchJson("/api/users/me/integrations/{$id}/scopes", [
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertUnprocessable();

        // 拒否された操作はトークンを変えない。
        $this->assertSame($tokenRowId, $this->tokenRowIdOf($id));
        $this->assertSame(0, $this->eventCount('application_integration.token_reissued', $id));
        $this->assertSame(0, $this->eventCount('application_integration.scopes_changed', $id));
    }

    public function test_a_normal_login_token_is_not_affected_by_a_disabled_integration(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);
        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk();

        // 連携ではない通常のトークン(SPAのログイン)は、同じ利用者の無効化された連携とは無関係に使える。
        $spaToken = $owner->createToken('spa')->plainTextToken;

        $this->withBearer($spaToken)->getJson('/api/access/me')->assertOk();
    }

    public function test_the_disabled_check_does_not_block_the_public_mcp_link_revoke_endpoint(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);
        $this->asOwner($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk();

        // mcp-link/revoke は共有シークレット認証の公開エンドポイント(連携トークンを使わない)。無効化中でも到達する。
        // 共有シークレットが無い呼び出しは別の理由で拒否されるが、integration_disabledの403にはならない。
        $response = $this->postJson('/api/integrations/mcp-link/revoke', []);

        $this->assertNotSame('integration_disabled', $response->json('error_code'));
    }
}
