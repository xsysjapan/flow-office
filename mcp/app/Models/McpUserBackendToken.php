<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * backend/ の個人連携Sanctumトークン(承認ページ経由のMCP連携で発行)を、
 * (mcp_user_id, passport_client_id)単位で暗号化して保持する。
 * mcp/はこのトークンを使ってbackend APIを呼び出すだけで、backendのDBには触れない。
 * 許可範囲はbackendの連携トークンのability(`/access/me`の`token_scopes`)が正で、mcp/には保存しない。
 * integration_idは連携台帳のID。
 */
class McpUserBackendToken extends Model
{
    protected $fillable = [
        'mcp_user_id',
        'passport_client_id',
        'encrypted_token',
        'integration_id',
        'last_used_at',
    ];

    protected $hidden = [
        'encrypted_token',
    ];

    protected $casts = [
        'last_used_at' => 'datetime',
    ];

    public function setPlainToken(string $token): void
    {
        $this->encrypted_token = Crypt::encryptString($token);
    }

    public function getPlainToken(): string
    {
        return Crypt::decryptString($this->encrypted_token);
    }
}
