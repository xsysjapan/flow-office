<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * backend/ の個人連携Sanctumトークン(承認ページ経由のMCP連携で発行)を、
 * (mcp_user_id, passport_client_id)単位で暗号化して保持する。
 * mcp/はこのトークンを使ってbackend APIを呼び出すだけで、backendのDBには触れない。
 * granted_scopes・integration_idは承認ページで社員が選んだ許可範囲と連携台帳のID。
 */
class McpUserBackendToken extends Model
{
    protected $fillable = [
        'mcp_user_id',
        'passport_client_id',
        'encrypted_token',
        'granted_scopes',
        'integration_id',
        'last_used_at',
    ];

    protected $hidden = [
        'encrypted_token',
    ];

    protected $casts = [
        'granted_scopes' => 'array',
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
