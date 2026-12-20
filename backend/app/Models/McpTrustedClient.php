<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 組織が認定しているMCPクライアント(Projection。docs/16-database-schema.md)。正は`mcp_client.trusted`/`untrusted`イベント
 * (McpClientTrustAggregate。docs/changesets/20261220-trusted-mcp-clients)。行のキーはMCPクライアントの`client_id`。
 */
#[Fillable(['client_id', 'client_name', 'redirect_host', 'trusted_by_user_id', 'trusted_by_user_name', 'trusted_at'])]
class McpTrustedClient extends Model
{
    protected $table = 'mcp_trusted_clients';

    protected $primaryKey = 'client_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'trusted_at' => 'datetime',
        ];
    }
}
