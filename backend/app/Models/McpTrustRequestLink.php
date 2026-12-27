<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * MCPクライアントの認定の依頼(ワークフロー)と対応表(mcp_trust_request_links)。
 * 派生データで、McpTrustRequestLinkProjector だけが書き込む。主キーはワークフローのUUID。
 * 依頼中(下書き・承認待ち)の判定は`open()`を使う。
 */
#[Fillable(['workflow_request_id', 'client_id', 'client_name', 'redirect_host', 'redirect_uris', 'requester_user_id', 'approver_user_id', 'purpose', 'status'])]
class McpTrustRequestLink extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_CANCELLED = 'cancelled';

    protected $primaryKey = 'workflow_request_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
        ];
    }

    /**
     * 依頼中(下書き・承認待ち)の依頼だけに絞る。
     *
     * @param  Builder<McpTrustRequestLink>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [self::STATUS_DRAFT, self::STATUS_PENDING]);
    }
}
