<?php

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Mcp\Support\AuthorizeIntent;
use App\Mcp\Support\LinkRequestSigner;
use App\Mcp\Support\LinkSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `login` ルート。未ログインで /oauth/authorize に来たユーザーをPassport標準の挙動で受け、
 * セッションに1回限りのnonce(10分)を保存して、署名付きrequestを付けてbackendのフロントエンドの
 * 承認ページ(/mcp-link)へリダイレクトする。ここではIDもパスワードも扱わない(SSOはbackend側)。
 */
class LoginController extends Controller
{
    public function __invoke(LinkSession $link, LinkRequestSigner $signer): RedirectResponse|Response
    {
        $intent = AuthorizeIntent::from($link->intendedUrl());
        if ($intent === null) {
            return response()->view('oauth.error', [
                'message' => '認可リクエストが見つからないか、無効です。',
            ], 400);
        }

        $nonce = $link->startNonce();

        return redirect()->away($signer->frontendUrl($intent, $nonce, route('oauth.link.callback')));
    }
}
