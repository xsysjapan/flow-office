<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * リフレッシュ要求1回につき1行の詳細な記録(oauth_refresh_attempts・調査用・一時的)。
 * 追記のみ。トークン・リフレッシュトークン・client_secret・リクエスト本文は保存しない。
 * 日時(received_at・finished_at)は datetime(3) に合わせて 'Y-m-d H:i:s.v' の文字列で書く(キャストしない)。
 * テーブルに created_at・updated_at は無い(received_at が受信時刻)。
 */
class OauthRefreshAttempt extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'request_id',
        'received_at',
        'finished_at',
        'duration_ms',
        'backend_check_ms',
        'outcome',
        'reason',
        'http_status',
        'client_id',
        'mcp_user_id',
        'family_id',
        'generation',
        'token_ref',
        'new_token_ref',
        'presented_state',
        'seconds_since_used',
        'inflight_same_token',
        'remote_ip',
        'forwarded_for',
        'user_agent',
        'http_protocol',
        'connection_header',
        'content_length',
    ];
}
