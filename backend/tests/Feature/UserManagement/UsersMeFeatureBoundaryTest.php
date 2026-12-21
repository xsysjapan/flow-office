<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\UserManagementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 本人用の`users/me/*`(連携・端末・認証キー)は`administration.users`Featureの対象外であることと、
 * 管理系の`users/*`は従来どおりFeatureで閉じていることを、Featureカタログ設定済みの環境で確かめる
 * (changesets/20261221-live-verification-fixes §1.1)。
 *
 * 期待値の根拠: 一般社員は`administration.users`を持たない。本人用APIは本人限定(ownerがログイン者)で
 * 判定するため、Feature除外で403にならず応答する。管理系の一覧・他人の詳細は権限(user.view)とFeature
 * (administration.users)の両方で403になる。
 */
class UsersMeFeatureBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 本番の認可境界を使う(レガシーテスト用の互換スイッチを切る)。
        config(['access_control.allow_unconfigured_catalog' => false]);
        $this->seed([UserManagementSeeder::class, AccessControlSeeder::class]);
    }

    private function employee(): User
    {
        // administration.users を持たない一般社員(ロールなし)。
        return User::factory()->create();
    }

    public function test_general_employee_can_reach_own_integrations_devices_and_authentication_keys(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee)->getJson('/api/users/me/integrations')->assertOk();
        $this->actingAs($employee)->getJson('/api/users/me/devices')->assertOk();
        $this->actingAs($employee)->getJson('/api/users/me/authentication-keys')->assertOk();
    }

    public function test_mcp_link_request_endpoint_is_not_blocked_by_feature_and_fails_only_on_its_own_validation(): void
    {
        $employee = $this->employee();

        // requestパラメータ無し=本来のバリデーション(422)。Feature起因の403ではないことを確認する。
        $this->actingAs($employee)->getJson('/api/users/me/integrations/mcp-link-requests')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['request']);
    }

    public function test_administration_user_endpoints_stay_forbidden_for_general_employee(): void
    {
        $employee = $this->employee();
        $otherUser = User::factory()->create();

        $this->actingAs($employee)->getJson('/api/users')->assertForbidden();
        $this->actingAs($employee)->getJson("/api/users/{$otherUser->id}")->assertForbidden();
    }
}
