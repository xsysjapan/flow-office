<?php

namespace App\OAuth\Grants;

use App\Mcp\Support\BackendLinkChecker;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use Psr\Http\Message\ServerRequestInterface;

/**
 * リフレッシュ時に、そのユーザー・クライアントのbackend連携が今も有効かを確かめる拡張点。
 * backendが失効条件(401、または403+account_inactive、または/access/meの403。BackendSession::needsRevocation)を
 * 返したら、Passportのトークン(access・refresh)を失効し
 * invalid_grantで拒否する。5xx・タイムアウトでは拒否しない(次のツール呼び出し時に再確認される)。
 */
class BackendCheckedRefreshTokenGrant extends RefreshTokenGrant
{
    protected function validateOldRefreshToken(ServerRequestInterface $request, string $clientId): array
    {
        $payload = parent::validateOldRefreshToken($request, $clientId);

        $userId = $payload['user_id'] ?? null;
        if ($userId !== null && ! app(BackendLinkChecker::class)->stillValid((int) $userId, $clientId)) {
            throw OAuthServerException::invalidRefreshToken('The backend integration is no longer active.');
        }

        return $payload;
    }
}
