<?php

use App\Http\Controllers\OAuth\ProtectedResourceMetadataController;
use App\Http\Controllers\OAuth\RegisterClientController;
use App\Http\Middleware\EnsureMcpEnabled;
use App\Http\Middleware\EnsureTokenNotRevoked;
use App\Http\Middleware\ValidateTokenResource;
use App\Mcp\Servers\FlowOfficeServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\AccessTokenController;

// ステートレスなMCP・OAuthエンドポイント(apiPrefixは空: /oauth/token・/.well-known/*・MCPをルート直下に置く)。
// MCP_ENABLED=false のときは全て503(EnsureMcpEnabled)。
Route::middleware(EnsureMcpEnabled::class)->group(function () {
    // アクセストークン発行(認可コード交換・リフレッシュ)。標準の Passport のコントローラ。
    // resource(RFC 8707)の検査は、コントローラ・グラント(認可コードの消費・backend確認)より前に行う。
    Route::post('/oauth/token', [AccessTokenController::class, 'issueToken'])
        ->middleware(['throttle:60,1', ValidateTokenResource::class])
        ->name('passport.token');

    // RFC 9728のPRM(/.well-known/oauth-protected-resource[/{path}])・RFC 8414の認可サーバーmetadata
    // (/.well-known/oauth-authorization-server[/{path}])。DCRは下で独自に登録する(throttle・拒否記録のため)。
    Mcp::oauthRoutes(registration: false);

    // サブパス配置でも、ホスト直下のパス付きPRM(/.well-known/oauth-protected-resource/flow-office/mcp)の
    // resourceがMCPのURLと一致するよう、標準の同URIのルートを置き換える(同名・同URI)。
    Route::get('/.well-known/oauth-protected-resource/{path}', ProtectedResourceMetadataController::class)
        ->where('path', '.*')
        ->name('mcp.oauth.protected-resource.nested');

    // DCR(/oauth/register)は既定で無効。有効時も未検証クライアントとして登録される。
    if (config('mcp.dcr_enabled')) {
        Route::post('/oauth/register', RegisterClientController::class)
            ->middleware('throttle:10,1')
            ->name('mcp.oauth.register');
    }

    // MCPエンドポイント(Streamable HTTP)。Bearer保護(Passportのauth:apiガード)。
    Mcp::web(config('mcp.path', '/'), FlowOfficeServer::class)
        ->middleware(['auth:api', EnsureTokenNotRevoked::class]);
});
