<?php

namespace Tests\Feature\Integration;

use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * 管理者による他の社員の連携の削除(`DELETE /integrations/{integration}`・権限`integration.manage`)と、
 * 本人用`POST /users/me/integrations/{id}/revoke`の管理者経路の置き換え。
 * changeset 20261224-admin-integration-delete 決定4・§5。
 */
class AdminIntegrationDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create(['name' => '管理 太郎', 'employee_number' => 'A-000']);
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => '管理者']));

        return $admin;
    }

    /** administration Feature(人事)は持つが integration.manage は持たない利用者。 */
    private function administrationOnlyUser(): User
    {
        $user = User::factory()->create();
        $this->assignRole($user, Role::query()->firstOrCreate(['code' => Role::HR_STAFF], ['name' => '人事担当']));

        return $user;
    }

    /**
     * 本人の連携を登録し、IDとトークン(行のID)を返す。
     *
     * @return array{0: string, 1: int}
     */
    private function registerFor(User $owner, string $name = '連携'): array
    {
        $id = $this->actingAs($owner)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::API_CLIENT,
            'client_name' => $name,
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertCreated()->json('integration.id');

        return [$id, (int) ApplicationIntegration::query()->findOrFail($id)->personal_access_token_id];
    }

    private function revokedEvents(string $integrationId): \Illuminate\Support\Collection
    {
        return DB::table('stored_events')
            ->where('event_class', 'application_integration.revoked')
            ->where('aggregate_uuid', $integrationId)
            ->get();
    }

    public function test_admin_deletes_another_employees_active_integration_with_reason_admin(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        [$id, $tokenRowId] = $this->registerFor($owner, '他人の有効');

        $this->actingAs($admin)->deleteJson("/api/integrations/{$id}")->assertNoContent();

        $row = ApplicationIntegration::query()->findOrFail($id);
        $this->assertSame('revoked', $row->status);
        $this->assertSame(IntegrationRevocationReason::ADMIN, $row->revoked_reason);
        // 連携トークンは削除される。
        $this->assertFalse(PersonalAccessToken::query()->whereKey($tokenRowId)->exists());

        $events = $this->revokedEvents($id);
        $this->assertCount(1, $events);
        $properties = json_decode($events->first()->event_properties, true);
        $this->assertSame(IntegrationRevocationReason::ADMIN, $properties['reason']);
        $this->assertSame($admin->id, $properties['revokedByUserId']);
    }

    public function test_admin_deletes_another_employees_disabled_integration(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        [$id, $tokenRowId] = $this->registerFor($owner, '他人の無効');
        $this->actingAs($owner)->postJson("/api/users/me/integrations/{$id}/disable")->assertOk();

        $this->actingAs($admin)->deleteJson("/api/integrations/{$id}")->assertNoContent();

        $this->assertSame('revoked', ApplicationIntegration::query()->findOrFail($id)->status);
        $this->assertFalse(PersonalAccessToken::query()->whereKey($tokenRowId)->exists());
        $this->assertSame(IntegrationRevocationReason::ADMIN, json_decode($this->revokedEvents($id)->first()->event_properties, true)['reason']);
    }

    public function test_the_deleted_integration_disappears_from_the_owners_list_and_the_admin_list(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner, '消える');
        [$kept] = $this->registerFor($owner, '残る');

        $this->actingAs($admin)->deleteJson("/api/integrations/{$id}")->assertNoContent();

        $ownerIds = collect($this->actingAs($owner)->getJson('/api/users/me/integrations')->assertOk()->json())->pluck('id')->all();
        $this->assertSame([$kept], $ownerIds);

        $adminIds = collect($this->actingAs($admin)->getJson('/api/integrations')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$kept], $adminIds);
    }

    public function test_deleting_again_is_idempotent_and_records_no_second_event(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);

        $this->actingAs($admin)->deleteJson("/api/integrations/{$id}")->assertNoContent();
        $this->actingAs($admin)->deleteJson("/api/integrations/{$id}")->assertNoContent();

        $this->assertSame('revoked', ApplicationIntegration::query()->findOrFail($id)->status);
        $this->assertCount(1, $this->revokedEvents($id));
    }

    public function test_an_employee_without_the_permission_cannot_delete_others_integrations(): void
    {
        $owner = User::factory()->create();
        $employee = User::factory()->create();
        [$id, $tokenRowId] = $this->registerFor($owner);

        $this->actingAs($employee)->deleteJson("/api/integrations/{$id}")->assertForbidden();

        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($id)->status);
        $this->assertTrue(PersonalAccessToken::query()->whereKey($tokenRowId)->exists());
        $this->assertCount(0, $this->revokedEvents($id));
    }

    public function test_an_administration_user_without_integration_manage_cannot_delete_others_integrations(): void
    {
        $owner = User::factory()->create();
        $hr = $this->administrationOnlyUser();
        [$id, $tokenRowId] = $this->registerFor($owner);

        // 管理用の一覧・削除の経路(DELETE /integrations)も、本人用の削除の経路(POST revoke)も拒否される。
        $this->actingAs($hr)->deleteJson("/api/integrations/{$id}")->assertForbidden();
        $this->actingAs($hr)->postJson("/api/users/me/integrations/{$id}/revoke")->assertForbidden();

        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($id)->status);
        $this->assertTrue(PersonalAccessToken::query()->whereKey($tokenRowId)->exists());
        $this->assertCount(0, $this->revokedEvents($id));
    }

    public function test_a_limited_token_of_an_admin_cannot_delete_others_integrations(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        [$id, $tokenRowId] = $this->registerFor($owner);
        $limited = $admin->createToken('limited', [IntegrationScopeType::PROFILE_SELF_READ])->plainTextToken;

        $this->withToken($limited)->deleteJson("/api/integrations/{$id}")->assertForbidden();

        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($id)->status);
        $this->assertTrue(PersonalAccessToken::query()->whereKey($tokenRowId)->exists());
    }

    public function test_an_admin_can_also_revoke_another_employees_integration_through_the_local_revoke_endpoint(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);

        $this->actingAs($admin)->postJson("/api/users/me/integrations/{$id}/revoke")
            ->assertOk()
            ->assertJsonPath('status', 'revoked');

        $this->assertSame(IntegrationRevocationReason::ADMIN, ApplicationIntegration::query()->findOrFail($id)->revoked_reason);
    }

    public function test_the_owner_still_deletes_their_own_integration_with_reason_user(): void
    {
        $owner = User::factory()->create();
        [$id, $tokenRowId] = $this->registerFor($owner);

        $this->actingAs($owner)->postJson("/api/users/me/integrations/{$id}/revoke")
            ->assertOk()
            ->assertJsonPath('status', 'revoked');

        $this->assertSame(IntegrationRevocationReason::USER, ApplicationIntegration::query()->findOrFail($id)->revoked_reason);
        $this->assertFalse(PersonalAccessToken::query()->whereKey($tokenRowId)->exists());
    }

    public function test_the_owner_without_the_permission_cannot_use_the_admin_delete_endpoint(): void
    {
        $owner = User::factory()->create();
        [$id] = $this->registerFor($owner);

        // 本人でも権限の無い利用者は管理用の削除の経路を使えない(本人の削除は POST revoke)。
        $this->actingAs($owner)->deleteJson("/api/integrations/{$id}")->assertForbidden();
        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($id)->status);
    }
}
