<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 組織が認定している接続先(リダイレクトURI)の一覧(Projection。docs/16-database-schema.md)。
 * 正は`mcp_destination.trusted`・`untrusted`・`refresh_policy_changed`イベント(McpDestinationTrustAggregate)。
 * 行のキーは接続先のキー(`McpDestinationUri::destinationId`。URLから決まるUUIDv5)。
 */
#[Fillable(['destination_id', 'redirect_uri', 'label', 'refresh_token_policy', 'trusted_by_user_id', 'trusted_by_user_name', 'trusted_at'])]
class McpTrustedDestination extends Model
{
    protected $table = 'mcp_trusted_destinations';

    protected $primaryKey = 'destination_id';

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
