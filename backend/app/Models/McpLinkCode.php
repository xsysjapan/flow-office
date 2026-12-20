<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * MCP連携のワンタイムコード(認証手続きの保持領域。docs/16-database-schema.md)。
 * 連携の許可の判断は`application_integration.registered`イベントが正で、ここは平文トークンを
 * `mcp/`へ1回だけ受け渡すための一時的な保管(交換後に`encrypted_token`は消す)。
 */
#[Fillable(['code_hash', 'nonce', 'integration_id', 'encrypted_token', 'expires_at', 'used_at', 'created_at'])]
class McpLinkCode extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ApplicationIntegration, $this>
     */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(ApplicationIntegration::class, 'integration_id');
    }
}
