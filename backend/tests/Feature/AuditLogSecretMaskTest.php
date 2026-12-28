<?php

namespace Tests\Feature;

use App\Models\AuthenticationKeyType;
use App\Models\AssetLendingMethod;
use App\Models\AssetManagementType;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

/**
 * 監査ログの応答で、秘密を示す名前の項目が [MASKED] になること(docs/03-architecture.md 3.12)。
 * 保存済みのイベントは変えず、応答の表示だけを変える。ID・通常の項目・イベント種別・日時は見える。
 */
class AuditLogSecretMaskTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->assignRole($this->admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
    }

    public function test_masks_sensitive_fields_including_nested_and_array_items_and_keeps_ids_and_plain_fields(): void
    {
        EloquentStoredEvent::query()->create([
            'event_class' => 'authentication_key.issued',
            'aggregate_uuid' => (string) Str::uuid(),
            'aggregate_version' => 1,
            'event_version' => 1,
            'meta_data' => [],
            'created_at' => now(),
            'event_properties' => [
                'userId' => 'user-1',
                'displayName' => '本社ICカード',
                'keyHash' => 'HASH-VALUE',
                'password' => null,
                'personalAccessTokenId' => 'token-id-1',
                'isTokenRevoked' => false,
                'tokenCount' => 2,
                'nested' => [
                    'apiKey' => 'NESTED-KEY',
                    'items' => [
                        ['clientSecret' => 'ARRAY-SECRET', 'label' => 'ok'],
                        ['qrToken' => 'QR-IN-ARRAY'],
                    ],
                ],
            ],
        ]);

        $response = $this->auditLog('/api/admin/audit-log', ['event_type' => 'authentication_key.issued']);
        $response->assertOk();

        $payload = $response->json('data.0.payload');
        $this->assertSame('authentication_key.issued', $response->json('data.0.event_type'));
        $this->assertNotNull($response->json('data.0.occurred_at'));

        $this->assertSame('[MASKED]', $payload['keyHash']);
        $this->assertSame('[MASKED]', $payload['password']);
        $this->assertSame('[MASKED]', $payload['nested']['apiKey']);
        $this->assertSame('[MASKED]', $payload['nested']['items'][0]['clientSecret']);
        $this->assertSame('[MASKED]', $payload['nested']['items'][1]['qrToken']);

        $this->assertSame('user-1', $payload['userId']);
        $this->assertSame('本社ICカード', $payload['displayName']);
        $this->assertSame('token-id-1', $payload['personalAccessTokenId']);
        $this->assertFalse($payload['isTokenRevoked']);
        $this->assertSame(2, $payload['tokenCount']);
        $this->assertSame('ok', $payload['nested']['items'][0]['label']);

        $raw = EloquentStoredEvent::query()->firstOrFail()->event_properties;
        $this->assertSame('HASH-VALUE', $raw['keyHash'], '保存済みのイベントが書き換わっている');
    }

    public function test_csv_export_masks_the_same_fields(): void
    {
        EloquentStoredEvent::query()->create([
            'event_class' => 'authentication_key.issued',
            'aggregate_uuid' => (string) Str::uuid(),
            'aggregate_version' => 1,
            'event_version' => 1,
            'meta_data' => [],
            'created_at' => now(),
            'event_properties' => ['keyHash' => 'CSV-HASH-VALUE', 'userId' => 'user-csv'],
        ]);

        $content = $this->auditLog('/api/admin/audit-log/export')->streamedContent();

        $this->assertStringNotContainsString('CSV-HASH-VALUE', $content);
        $this->assertStringContainsString('[MASKED]', $content);
        $this->assertStringContainsString('user-csv', $content);
    }

    public function test_issued_authentication_key_shows_its_key_hash_as_masked_in_the_audit_log(): void
    {
        $this->actingAs(User::factory()->create())->postJson('/api/users/me/authentication-keys', [
            'key_type' => AuthenticationKeyType::NFC_UID,
            'display_name' => 'マスク確認カード',
            'raw_key_value' => 'NFC-UID-MASK-CHECK',
        ])->assertCreated();

        $response = $this->auditLog('/api/admin/audit-log', ['event_type' => 'authentication_key.issued']);
        $response->assertOk();

        $payload = $response->json('data.0.payload');
        $this->assertSame('[MASKED]', $payload['keyHash']);
        $this->assertSame('マスク確認カード', $payload['displayName']);
        $this->assertStringNotContainsString('NFC-UID-MASK-CHECK', (string) $response->getContent());

        $stored = EloquentStoredEvent::query()->where('event_class', 'authentication_key.issued')->firstOrFail();
        $this->assertNotSame('[MASKED]', $stored->event_properties['keyHash'], '保存済みのkeyHashが書き換わっている');
    }

    public function test_registered_asset_shows_its_qr_token_as_masked_in_the_audit_log(): void
    {
        $manager = User::factory()->create();
        $this->grantAssetManage($manager);

        $this->actingAs($manager)->postJson('/api/assets', [
            'asset_no' => 'EQ-MASK-001',
            'name' => 'マスク確認PC',
            'category' => 'PC',
            'management_type' => AssetManagementType::LENDING,
            'lending_method' => AssetLendingMethod::BACKOFFICE,
        ])->assertCreated();

        $response = $this->auditLog('/api/admin/audit-log', ['event_type' => 'asset.registered']);
        $response->assertOk();

        $payload = $response->json('data.0.payload');
        $this->assertSame('[MASKED]', $payload['qrToken']);
        $this->assertSame('EQ-MASK-001', $payload['assetNo']);
        $this->assertSame('マスク確認PC', $payload['name']);

        $stored = EloquentStoredEvent::query()->where('event_class', 'asset.registered')->firstOrFail();
        $this->assertNotSame('[MASKED]', $stored->event_properties['qrToken'], '保存済みのqrTokenが書き換わっている');
    }

    /**
     * 管理者として監査ログAPIを呼ぶ(AuditLogOperationRouteTest と同じ方法)。
     */
    public function test_a_policy_setting_is_shown_while_secret_values_stay_masked(): void
    {
        EloquentStoredEvent::query()->create([
            'event_class' => 'oauth_auto_trust_rule.registered',
            'aggregate_uuid' => (string) Str::uuid(),
            'aggregate_version' => 1,
            'event_version' => 1,
            'meta_data' => [],
            'created_at' => now(),
            'event_properties' => [
                'redirectUrl' => 'https://agent.meta.ai/api/hatch/oauth/callback',
                'initialRefreshTokenPolicy' => 'reuse',
                'keyHash' => 'HASH-FOR-POLICY-CASE',
                'qrToken' => 'QR-FOR-POLICY-CASE',
                'personalAccessToken' => 'PAT-FOR-POLICY-CASE',
                'personalAccessTokenId' => 'token-id-policy',
            ],
        ]);

        $response = $this->auditLog('/api/admin/audit-log', ['event_type' => 'oauth_auto_trust_rule.registered']);
        $response->assertOk();

        $payload = $response->json('data.0.payload');
        $this->assertSame('reuse', $payload['initialRefreshTokenPolicy'], 'リフレッシュトークンの更新方式の設定は見える');
        $this->assertSame('[MASKED]', $payload['keyHash']);
        $this->assertSame('[MASKED]', $payload['qrToken']);
        $this->assertSame('[MASKED]', $payload['personalAccessToken']);
        $this->assertSame('token-id-policy', $payload['personalAccessTokenId']);
        $this->assertStringNotContainsString('PAT-FOR-POLICY-CASE', (string) $response->getContent());
    }

    private function auditLog(string $path, array $query = [])
    {
        $this->app['auth']->forgetGuards();
        $url = $path.($query === [] ? '' : '?'.http_build_query($query));

        return $this->flushHeaders()->actingAs($this->admin)->getJson($url);
    }

    /**
     * asset.manage(global scope)をこのユーザー専用のRoleに付与する(AssetApiTest と同じ方法)。
     */
    private function grantAssetManage(User $user): void
    {
        DB::table('permissions')->updateOrInsert(
            ['code' => 'asset.manage'],
            ['resource' => 'asset', 'action' => 'manage', 'created_at' => now(), 'updated_at' => now()],
        );
        $permissionId = DB::table('permissions')->where('code', 'asset.manage')->value('id');
        DB::table('permission_scope_types')->insertOrIgnore(['permission_id' => $permissionId, 'scope_type' => 'global']);

        $role = Role::query()->create(['code' => 'ASSET_MANAGER_'.Str::upper(Str::random(12)), 'name' => 'Asset Manager (test)']);
        DB::table('permission_role')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionId]);

        RoleAssignment::query()->create([
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role_id' => $role->id,
            'scope_type' => 'global',
            'scope_group_id' => null,
            'includes_descendants' => false,
            'status' => 'active',
            'assigned_by' => $user->id,
        ]);
    }
}
