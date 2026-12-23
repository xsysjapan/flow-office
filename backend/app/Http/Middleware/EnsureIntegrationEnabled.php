<?php

namespace App\Http\Middleware;

use App\Models\ApplicationIntegration;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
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
            if ($token instanceof PersonalAccessToken && $this->isDisabledIntegrationToken($token)) {
                return response()->json(['message' => 'この連携は無効化されています。', 'error_code' => 'integration_disabled'], 403);
            }
        }

        return $next($request);
    }

    private function isDisabledIntegrationToken(PersonalAccessToken $token): bool
    {
        return ApplicationIntegration::query()
            ->where('personal_access_token_id', $token->getKey())
            ->where('status', 'disabled')
            ->exists();
    }
}
