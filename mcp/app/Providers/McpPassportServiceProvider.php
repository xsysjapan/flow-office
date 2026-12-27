<?php

namespace App\Providers;

use App\OAuth\Grants\BackendCheckedRefreshTokenGrant;
use App\OAuth\Grants\S256OnlyAuthCodeGrant;
use App\OAuth\Repositories\FamilyRefreshTokenRepository;
use App\OAuth\ResponseTypes\PresentedRefreshTokenBearerResponse;
use DateInterval;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;

/**
 * Laravel Passport のサービスプロバイダの差し替え(composer.json の dont-discover で標準を無効化)。
 *
 * - 有効にするグラントは認可コード(S256のみ)とリフレッシュトークンだけにする
 *   (client_credentials・パスワード・implicit・device codeは有効にしない)。
 * - Passport標準のルートは登録しない。必要なルートだけを routes/api.php・routes/web.php に
 *   同名(passport.token・passport.authorizations.authorize)で登録する。laravel/mcpの
 *   メタデータがこの名前でURLを組み立てるため。
 */
class McpPassportServiceProvider extends PassportServiceProvider
{
    protected function registerRoutes(): void
    {
        // routes/api.php・routes/web.php で必要なルートのみ登録する。
    }

    protected function registerAuthorizationServer(): void
    {
        $this->app->singleton(AuthorizationServer::class, fn () => tap(
            $this->makeAuthorizationServer(new PresentedRefreshTokenBearerResponse),
            function (AuthorizationServer $server): void {
                $server->enableGrantType($this->makeAuthCodeGrant(), Passport::tokensExpireIn());
                $server->enableGrantType($this->makeRefreshTokenGrant(), Passport::tokensExpireIn());
            }
        ));
    }

    protected function buildAuthCodeGrant(): AuthCodeGrant
    {
        return new S256OnlyAuthCodeGrant(
            $this->app->make(AuthCodeRepository::class),
            $this->app->make(FamilyRefreshTokenRepository::class),
            new DateInterval('PT10M'),
        );
    }

    protected function makeRefreshTokenGrant(): RefreshTokenGrant
    {
        return tap(new BackendCheckedRefreshTokenGrant(
            $this->app->make(FamilyRefreshTokenRepository::class)
        ), function (RefreshTokenGrant $grant): void {
            $grant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());
        });
    }
}
