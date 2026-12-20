<?php

namespace App\OAuth\Grants;

use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 認可コード+PKCEのうち、S256だけを受け付ける。
 *
 * league/oauth2-server の AuthCodeGrant は既定で plain を受理し、code_challenge_method の省略時も
 * plain として扱う(検証器の一覧が private のため取り外せない)。そのため認可リクエストの検証後に、
 * code_challenge の必須化と code_challenge_method=S256 の固定を行う。コードはこの検証を通った
 * リクエストからしか発行されないので、トークン交換側でも plain のコードは存在しない。
 * エラーはリダイレクト先(検証済みのredirect_uri)へ invalid_request として返す。
 */
class S256OnlyAuthCodeGrant extends AuthCodeGrant
{
    public function validateAuthorizationRequest(ServerRequestInterface $request): AuthorizationRequestInterface
    {
        $authRequest = parent::validateAuthorizationRequest($request);

        if ($authRequest->getCodeChallenge() === null || $authRequest->getCodeChallenge() === '') {
            throw $this->withRedirect(
                OAuthServerException::invalidRequest('code_challenge', 'Code challenge must be provided (PKCE with S256 is required).'),
                $authRequest,
            );
        }

        if ($authRequest->getCodeChallengeMethod() !== 'S256') {
            throw $this->withRedirect(
                OAuthServerException::invalidRequest('code_challenge_method', 'Code challenge method must be `S256`.'),
                $authRequest,
            );
        }

        return $authRequest;
    }

    private function withRedirect(OAuthServerException $e, AuthorizationRequestInterface $authRequest): OAuthServerException
    {
        $redirectUri = $authRequest->getRedirectUri();
        if ($redirectUri === null || $redirectUri === '') {
            return $e;
        }

        $e = new OAuthServerException($e->getMessage(), $e->getCode(), $e->getErrorType(), $e->getHttpStatusCode(), $e->getHint(), $redirectUri);
        $e->setPayload([...$e->getPayload(), 'state' => $authRequest->getState()]);

        return $e;
    }
}
