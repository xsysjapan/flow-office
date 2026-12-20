<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * mcp/ 上での人間ユーザー。backend/のusersテーブルとは独立した別データで、識別子は
 * backendの交換API(POST /integrations/mcp-link/exchange)が返すメールアドレス。
 * このアプリ自体は認証手段(パスワード等)を持たない。Passportのユーザー(auth:apiガード)と、
 * /oauth/authorize を通すためだけの1回限りのWebセッションのユーザー(webガード)を兼ねる。
 * 整数ID(Passportのuser_idは符号なしbigint)。
 */
class McpUser extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    protected $fillable = [
        'email',
        'display_name',
    ];

    /**
     * (mcp_user, Passportクライアント)ごとのbackend連携トークン。
     */
    public function backendTokens(): HasMany
    {
        return $this->hasMany(McpUserBackendToken::class);
    }
}
