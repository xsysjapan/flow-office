<?php

namespace App\OAuth\ResponseTypes;

use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;

/**
 * 機密クライアントの更新(リフレッシュトークンを入れ替えない。docs/changesets/20261227-confidential-client-refresh 決定1)で、
 * 応答の refresh_token に、受け取ったリフレッシュトークンの文字列をそのまま返す。
 *
 * league の BearerTokenResponse は、リフレッシュトークンの応答値を毎回 encrypt() で作る(暗号化は乱数を使うため、
 * 同じIDの行でも文字列が変わる)。このクラスは、受け取った文字列を設定しているときだけ、encrypt() の結果の代わりに返す。
 * encrypt() を呼ぶのは BearerTokenResponse::generateHttpResponse がリフレッシュトークンの値を作るときだけなので、
 * 設定していない(入れ替えの)更新は従来どおり暗号化する。vendor は編集しない。
 *
 * AuthorizationServer に渡す応答の型はこのクラスにする(McpPassportServiceProvider)。
 */
class PresentedRefreshTokenBearerResponse extends BearerTokenResponse
{
    private ?string $presentedRefreshToken = null;

    /** 応答の refresh_token に載せる、リクエストで受け取った文字列。 */
    public function setPresentedRefreshToken(string $refreshToken): void
    {
        $this->presentedRefreshToken = $refreshToken;
    }

    protected function encrypt(string $unencryptedData): string
    {
        return $this->presentedRefreshToken ?? parent::encrypt($unencryptedData);
    }
}
