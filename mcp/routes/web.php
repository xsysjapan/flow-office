<?php

use App\Http\Controllers\OAuth\AuthorizationController;
use App\Http\Controllers\OAuth\LinkCallbackController;
use App\Http\Controllers\OAuth\LoginController;
use App\Http\Middleware\EnsureMcpEnabled;
use Illuminate\Support\Facades\Route;

// ブラウザ(Webセッション)を使うOAuth認可のエンドポイント。MCP_ENABLED=false のときは503。
Route::middleware(EnsureMcpEnabled::class)->group(function () {
    // 標準の認可エンドポイント(Passport)。未ログインなら `login` ルートへリダイレクトされ、
    // 元のURLがセッションの url.intended に保存される。
    Route::get('/oauth/authorize', [AuthorizationController::class, 'authorize'])
        ->name('passport.authorizations.authorize');

    // backendのフロントエンドの承認ページ(/mcp-link)へ進む入口。
    Route::get('/oauth/login', LoginController::class)->name('login');

    // 承認ページからの戻り先(承認: ?code= / キャンセル: ?error=access_denied)。
    Route::get('/oauth/link/callback', LinkCallbackController::class)->name('oauth.link.callback');
});
