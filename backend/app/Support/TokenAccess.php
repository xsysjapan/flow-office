<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * 現在のリクエストがフルアクセス(通常の人間向けログイン)かを判定する唯一の実装。
 *
 * Sanctumトークンがability`*`を持つ場合、トークンを持たない場合(セッション認証・テストのactingAs())、
 * トークンが`can`を持たない場合はフルアクセスとして扱う。承認者検索の限定トークン等
 * (`*`能力を持たないSanctumトークン)だけがfalseになる。
 */
class TokenAccess
{
    public static function hasFullAccess(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        return $token === null || ! method_exists($token, 'can') || $token->can('*');
    }
}
