<?php

namespace Tests\Unit\Support;

use App\Models\ApplicationIntegration;
use App\Models\Device;
use App\Models\DeviceOwnerType;
use App\Models\IntegrationClientType;
use App\Models\IntegrationOwnerType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use App\Support\OperationContextResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * 認証情報から入力元を決める解決クラスの網羅(web/integration/device と、限定トークンの扱い)。
 */
class OperationContextResolverTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  object|null  $user  ユーザー(トークン付きの場合はwithAccessTokenで現在のトークンを設定済み)
     */
    private function requestAs(?object $user): Request
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function resolve(?object $user): array
    {
        return (new OperationContextResolver)->resolve($this->requestAs($user))->toMetaData();
    }

    public function test_unauthenticated_request_is_web(): void
    {
        $this->assertSame(['operation_route' => 'web'], $this->resolve(null));
    }

    public function test_session_user_without_token_is_web(): void
    {
        $user = User::factory()->create();

        $this->assertSame(['operation_route' => 'web'], $this->resolve($user));
    }

    public function test_spa_token_with_wildcard_ability_is_web(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('api', ['*']);

        $this->assertSame(['operation_route' => 'web'], $this->resolve($user->withAccessToken($token->accessToken)));
    }

    public function test_limited_token_with_a_registered_integration_is_integration_with_its_client_type(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('Claude連携', [IntegrationScopeType::ATTENDANCE_SELF_CLOCK]);
        $integration = ApplicationIntegration::query()->create([
            'owner_type' => IntegrationOwnerType::PERSONAL,
            'owner_user_id' => $user->id,
            'client_type' => IntegrationClientType::MCP_CLIENT,
            'client_name' => 'Claude',
            'personal_access_token_id' => $token->accessToken->id,
            'status' => 'active',
            'registered_by_user_id' => $user->id,
        ]);

        $this->assertSame(
            ['operation_route' => 'integration', 'integration_id' => $integration->id, 'integration_client_type' => 'mcp_client'],
            $this->resolve($user->withAccessToken($token->accessToken)),
        );
    }

    public function test_limited_token_without_an_integration_row_is_integration_without_client_type(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('orphan', [IntegrationScopeType::ATTENDANCE_SELF_CLOCK]);

        // webにフォールバックしないこと(限定トークンはintegration、連携行・client_typeは付けない)。
        $this->assertSame(['operation_route' => 'integration'], $this->resolve($user->withAccessToken($token->accessToken)));
    }

    public function test_device_is_device_with_its_id(): void
    {
        $device = Device::factory()->create(['owner_type' => DeviceOwnerType::ORGANIZATION_SHARED]);
        $token = $device->createToken('device', ['recorder:punch']);

        $this->assertSame(
            ['operation_route' => 'device', 'device_id' => (string) $device->id],
            $this->resolve($device->withAccessToken($token->accessToken)),
        );
    }
}
