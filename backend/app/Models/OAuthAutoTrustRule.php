<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 自動信頼ルール(リダイレクトURL(完全一致)ごとの初期設定。Projection。docs/16-database-schema.md)。
 * 正は`oauth_auto_trust_rule.registered`・`initial_state_changed`・`deleted`イベント(OAuthAutoTrustRuleAggregate)。
 * 行のキーは正規化したURLから決まるUUIDv5(`OAuthRedirectUrl::ruleId`)。
 */
#[Fillable([
    'rule_id', 'redirect_url', 'label', 'initial_trusted', 'initial_refresh_token_policy', 'source',
    'created_by_user_id', 'created_by_user_name', 'first_client_id', 'created_at',
    'initial_state_changed_by_user_id', 'initial_state_changed_by_user_name', 'initial_state_changed_at',
])]
class OAuthAutoTrustRule extends Model
{
    protected $table = 'oauth_auto_trust_rules';

    protected $primaryKey = 'rule_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'initial_trusted' => 'boolean',
            'created_at' => 'datetime',
            'initial_state_changed_at' => 'datetime',
        ];
    }
}
