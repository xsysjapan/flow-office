<?php

namespace App\Http\Middleware;

use App\Domain\Integration\Exceptions\OAuthClientBlockedException;
use App\Domain\Integration\Services\RefreshTokenPolicyResolver;
use App\Models\ApplicationIntegration;
use App\Models\OAuthClientState;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * ブロック中のOAuth2クライアントの連携のトークンによる呼び出しを403(`error_code=client_blocked`)で拒否する
 * (docs/changesets/20261227-oauth-client-trust 仕様確定事項10)。連携の無効化(下記`integration_disabled`)と同じ位置・同じ形の応答で、
 * トークンは失効させない(ブロック解除で即時に戻る)。`client_blocked`と`integration_disabled`が両方あるときは`client_blocked`を優先する。
 * 判定は、連携のclient_id(`application_integrations.client_id`)の`oauth_client_states.blocked`を主キーで引く1クエリ。
 * client_idの無い連携(個人トークン・旧い連携)はブロックの対象外。
 *
 * 無効化された連携(`application_integrations.status='disabled'`)のトークンによる呼び出しを403で拒否する
 * (changeset 20261224-integration-disable-enable-delete 決定5)。
 *
 * - トークンは削除されていない(有効化すれば同じトークンでそのまま使える)。`revoked`はトークンが削除済みのため401になる。
 * - 判定は、現在のトークンの`personal_access_tokens.id`が`status='disabled'`の連携に紐づくかを1クエリで行う。
 *   連携でないトークン(通常のログイン・SPA)は連携の行が無いので通す。
 * - 認証済みグループ(`auth:sanctum`・`account.active`の後ろ)に付ける。公開エンドポイント(mcp-link/exchange・revoke)は対象外。
 */
final class EnsureIntegrationEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User) {
            $token = $user->currentAccessToken();
            $integration = $token instanceof PersonalAccessToken ? $this->integrationOf($token) : null;

            if ($integration !== null) {
                if ($this->isBlockedClient($integration->client_id)) {
                    return response()->json(['message' => 'このOAuth2クライアントはブロックされています。管理者に確認してください。', 'error_code' => OAuthClientBlockedException::ERROR_CODE, 'refresh_token_policy' => $this->policyOf($integration)], 403);
                }

                if ($integration->status === 'disabled') {
                    return response()->json(['message' => 'この連携は無効化されています。', 'error_code' => 'integration_disabled', 'refresh_token_policy' => $this->policyOf($integration)], 403);
                }
            }
        }

        return $next($request);
    }

    /**
     * 停止中の応答にもリフレッシュトークンの更新方式を載せる(`/access/me`の200と同じ値。クライアント不明は null)。
     * mcpはこれを読んでリフレッシュの毎回更新を決めるため、ブロック・無効化の間も扱いを変えない(解除後に古いリフレッシュトークンが失効するのを防ぐ)。
     */
    private function policyOf(ApplicationIntegration $integration): ?string
    {
        return app(RefreshTokenPolicyResolver::class)->resolve($integration->client_id);
    }

    private function integrationOf(PersonalAccessToken $token): ?ApplicationIntegration
    {
        return ApplicationIntegration::query()
            ->where('personal_access_token_id', $token->getKey())
            ->first(['id', 'status', 'client_id']);
    }

    private function isBlockedClient(?string $clientId): bool
    {
        if ($clientId === null || $clientId === '') {
            return false;
        }

        return OAuthClientState::query()->whereKey($clientId)->where('blocked', true)->exists();
    }
}
