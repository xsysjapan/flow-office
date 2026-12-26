<?php

namespace App\OAuth\Grants;

use App\Http\Middleware\AuditRefreshGrant;
use App\Mcp\Support\BackendLinkChecker;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use Psr\Http\Message\ServerRequestInterface;

/**
 * リフレッシュ時に、そのユーザー・クライアントのbackend連携が今も有効かを確かめる拡張点。
 * backendが失効条件(401、または403+account_inactive、または/access/meの403。BackendSession::needsRevocation)を
 * 返したら、Passportのトークン(access・refresh)を失効し
 * invalid_grantで拒否する。5xx・タイムアウトでは拒否しない(次のツール呼び出し時に再確認される)。
 *
 * 拒否の理由(連携の行なし/backendの確認で失敗)は、監査(AuditRefreshGrant)が理由コードとして記録できるよう
 * このリクエストの属性に残す。応答(エラーの種類・本文)は変えない。
 */
class BackendCheckedRefreshTokenGrant extends RefreshTokenGrant
{
    protected function validateOldRefreshToken(ServerRequestInterface $request, string $clientId): array
    {
        $payload = parent::validateOldRefreshToken($request, $clientId);

        $userId = $payload['user_id'] ?? null;
        if ($userId !== null) {
            AuditRefreshGrant::remember(['user_id' => (int) $userId]);

            $check = app(BackendLinkChecker::class)->check((int) $userId, $clientId);
            if (! $check['valid']) {
                AuditRefreshGrant::remember(['reason' => $check['reason'], 'status' => $check['status'], 'path' => $check['path']]);

                throw OAuthServerException::invalidRefreshToken('The backend integration is no longer active.');
            }
        }

        return $payload;
    }
}
