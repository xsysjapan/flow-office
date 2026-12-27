<?php

namespace App\OAuth\Grants;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestEvent;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 公開クライアント(token_endpoint_auth_method=none。secret なし)が、client_secret または
 * Authorization: Basic を付けて /oauth/token に来た要求を invalid_client で拒否する
 * (docs/changesets/20261227-oauth-client-auth-method 決定事項3)。
 *
 * league/oauth2-server は、公開クライアントのシークレットを検査しない(検査は機密のときだけ)。
 * そのため公開クライアントに対しては、シークレットが付いていたら何もせずに通ってしまう。
 * client_id だけの公開クライアントの要求(従来どおり)は変えない。
 *
 * 機密クライアントの検査(Basic・POSTのどちらでも認証できる。誤り・無しの扱い)は親クラスのまま。
 */
trait RejectsClientSecretForPublicClient
{
    /**
     * @throws OAuthServerException
     */
    protected function validateClient(ServerRequestInterface $request): ClientEntityInterface
    {
        [$clientId] = $this->getClientCredentials($request);

        $client = $this->getClientEntityOrFail($clientId, $request);

        if (! $client->isConfidential() && $this->clientSecretPresented($request)) {
            $this->getEmitter()->emit(new RequestEvent(RequestEvent::CLIENT_AUTHENTICATION_FAILED, $request));

            throw OAuthServerException::invalidClient($request);
        }

        return parent::validateClient($request);
    }

    /** client_secret(本文)か、Authorization ヘッダーの Basic が付いているか。 */
    private function clientSecretPresented(ServerRequestInterface $request): bool
    {
        $authorization = strtolower(trim($request->getHeaderLine('Authorization')));

        return str_starts_with($authorization, 'basic ')
            || $this->getRequestParameter('client_secret', $request) !== null;
    }
}
