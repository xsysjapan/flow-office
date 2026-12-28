<?php

namespace App\Http\Controllers\Api;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\Integration\Services\RefreshTokenPolicyResolver;
use App\Http\Controllers\Controller;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Support\TokenAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use OpenApi\Attributes as OA;

class EffectiveAccessController extends Controller
{
    #[OA\Get(
        path: '/access/me',
        operationId: 'access.me',
        summary: '自分の実効Feature・Permission・現在のトークンのスコープを取得する',
        description: '`token_scopes`は現在のトークンのability。通常のログイン(フルアクセス)は`["*"]`、連携の限定トークンはその許可する操作の配列。MCPは実行時にこれで許可を照合する。`refresh_token_policy`は、MCP連携のトークンのときだけ値が入る(それ以外は null)。`rotate`=更新のたびにリフレッシュトークンを入れ替える(既定)、`reuse`=入れ替えない(OAuth2クライアントの更新用の鍵の扱い。規格から外れる例外。設定の変更は次の更新から効く。クライアントが未記録のものは`rotate`。client_idが無い旧い連携は null。機密クライアントは、mcp側が常に入れ替えない)。',
        tags: ['認証'],
        responses: [
            new OA\Response(response: 200, description: 'features・permissions・global_permissions・explanation・token_scopes・refresh_token_policy(rotate|reuse|null)'),
            new OA\Response(response: 403, description: '連携の停止(`error_code: "client_blocked"`・`"integration_disabled"`。本文に`refresh_token_policy`(rotate|reuse|null)を含む)か、アカウントが利用できない(退職・無効化・停止・承認待ち)。本文に`error_code: "account_inactive"`を含む。機能・権限不足の403には`error_code`は付かない'),
        ],
    )]
    public function __invoke(Request $request, EffectiveAccessResolver $resolver, RefreshTokenPolicyResolver $refreshTokenPolicy): JsonResponse
    {
        return response()->json([
            'features' => $resolver->features($request->user()),
            'permissions' => $resolver->permissions($request->user()),
            'global_permissions' => $resolver->permissions($request->user())->filter(fn (string $permission) => $resolver->hasGlobalPermission($request->user(), $permission))->values(),
            'explanation' => $resolver->explain($request->user()),
            'token_scopes' => $this->tokenScopes($request),
            'refresh_token_policy' => $this->refreshTokenPolicy($request, $refreshTokenPolicy),
        ]);
    }

    /**
     * MCP連携のトークンのリフレッシュトークンの扱い。連携の行を現在のトークンから引き、連携のOAuth2クライアントの値から毎回導出する。
     * MCP連携以外のトークン(ログイン・個人トークン・端末)は null。
     */
    private function refreshTokenPolicy(Request $request, RefreshTokenPolicyResolver $resolver): ?string
    {
        $token = $request->user()->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return null;
        }

        $integration = ApplicationIntegration::query()
            ->where('personal_access_token_id', $token->getKey())
            ->where('client_type', IntegrationClientType::MCP_CLIENT)
            ->first();

        return $integration === null ? null : $resolver->resolve($integration->client_id);
    }

    /**
     * 現在のトークンのability。フルアクセスは`["*"]`。
     *
     * @return array<int, string>
     */
    private function tokenScopes(Request $request): array
    {
        if (TokenAccess::hasFullAccess($request)) {
            return ['*'];
        }

        return array_values($request->user()->currentAccessToken()->abilities);
    }
}
