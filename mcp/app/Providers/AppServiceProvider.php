<?php

namespace App\Providers;

use App\Http\Controllers\OAuth\AuthorizationController;
use App\Http\Middleware\AddInvalidTokenChallenge;
use App\Http\Responses\ConsentNotAvailableResponse;
use App\Mcp\Support\BackendSession;
use App\Models\McpClient;
use App\UseCases\Persistence\EloquentDraftRepository;
use App\UseCases\Ports\BackendPort;
use App\UseCases\Ports\DraftRepository;
use Carbon\CarbonInterval;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 1回のMCPリクエストごとに、認証ユーザー×クライアントのbackend連携を解決するコンテキスト。
        $this->app->scoped(BackendSession::class);

        // ユースケースのポート(App\UseCases)。BackendPortは呼び出し単位の連携トークンのクライアント(BackendSession)を返す。
        // ツールはユースケースへ$clientを直接渡すため、この束縛はコンテナ経由で解決された場合の既定。
        $this->app->bind(BackendPort::class, fn ($app) => $app->make(BackendSession::class)->client()
            ?? throw new \RuntimeException('flow-officeとの連携が見つからないため、backend APIを呼び出せません。'));
        $this->app->bind(DraftRepository::class, EloquentDraftRepository::class);

        // MCPの401のWWW-Authenticateに error="invalid_token" を足す(トークンを送って拒否されたときだけ。App\Http\Middleware\AddInvalidTokenChallenge)。
        // vendorのミドルウェアは全体・ルートの両方から呼ばれるため、コンテナの束縛で拡張版に差し替える(vendorは編集しない)。
        $this->app->bind(AddWwwAuthenticateHeader::class, AddInvalidTokenChallenge::class);

        // Passport標準の同意画面は使わない(承認はbackendのフロントエンドの承認ページ)。
        $this->app->bind(AuthorizationViewResponse::class, ConsentNotAvailableResponse::class);

        // Passport標準のAuthorizationControllerにしかStatefulGuardの文脈束縛が無いため、継承クラスにも与える。
        $this->app->when(AuthorizationController::class)
            ->needs(StatefulGuard::class)
            ->give(fn () => Auth::guard('web'));
    }

    public function boot(): void
    {
        // Caddy/本番Apacheがサブパス(/flow-office/mcp)を剥がしてこのアプリへ転送するため、
        // リクエストのroot URLにはサブパスの情報が含まれない。route()/url()がAPP_URL(サブパス込み)を
        // 起点にURLを生成するよう強制する。OAuthメタデータ(issuer・resource・各エンドポイント)も
        // Hostヘッダーからは生成されず、APP_URLに固定される。
        if ($url = config('app.url')) {
            URL::forceRootUrl($url);
            // スキームもAPP_URLに固定する(プロキシがX-Forwarded-Protoを渡さなくても、メタデータ・
            // リダイレクトのURLがhttpに落ちない)。
            if (is_string($scheme = parse_url($url, PHP_URL_SCHEME))) {
                URL::forceScheme($scheme);
            }
        }

        Passport::useClientModel(McpClient::class);
        Passport::tokensCan(['mcp:use' => 'flow-officeのMCPサーバーを利用する']);
        Passport::setDefaultScope('mcp:use');
        Passport::tokensExpireIn(CarbonInterval::minutes((int) config('mcp.oauth.access_token_ttl_minutes', 15)));
        Passport::refreshTokensExpireIn(CarbonInterval::days((int) config('mcp.oauth.refresh_token_ttl_days', 30)));
        Passport::$deviceCodeGrantEnabled = false;
    }
}
