<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * OAuth2クライアントの状態(信頼・ブロック・リフレッシュトークンの更新方式。Projection。docs/16-database-schema.md)。
 * 正は`oauth_client.*`イベント(OAuthClientAggregate。docs/changesets/20261227-oauth-client-trust)。行のキーはmcpが発番した`client_id`。
 * 削除されたクライアントの行は無い(`oauth_client.deleted`で行を消す)。`trusted_changed_*`は最後に信頼・解除した人と日時
 * (記録・登録のときは、その時点。自動の記録は変更者なし)。`blocked_changed_*`は最後にブロック・解除した人と日時。
 */
#[Fillable([
    'client_id', 'client_name', 'redirect_uris', 'trusted', 'trust_basis', 'rule_snapshots', 'blocked',
    'refresh_token_policy', 'is_confidential', 'recorded_at',
    'registered_by_user_id', 'trusted_changed_by_user_id', 'trusted_changed_by_user_name', 'trusted_changed_at',
    'blocked_changed_by_user_id', 'blocked_changed_by_user_name', 'blocked_changed_at',
])]
class OAuthClientState extends Model
{
    protected $table = 'oauth_client_states';

    protected $primaryKey = 'client_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'rule_snapshots' => 'array',
            'trusted' => 'boolean',
            'blocked' => 'boolean',
            'is_confidential' => 'boolean',
            'recorded_at' => 'datetime',
            'trusted_changed_at' => 'datetime',
            'blocked_changed_at' => 'datetime',
        ];
    }
}
