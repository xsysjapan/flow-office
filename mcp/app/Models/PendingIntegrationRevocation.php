<?php

namespace App\Models;

use App\Mcp\Support\IntegrationRevocationNotifier;
use Illuminate\Database\Eloquent\Model;

/**
 * backendへ送れなかった連携の失効通知の再送待ち(pending_integration_revocations)。
 * 送れた行・上限(12回)に達した行は削除する。owner_email はログに出さない。
 */
class PendingIntegrationRevocation extends Model
{
    protected $fillable = [
        'integration_id',
        'owner_email',
        'reason',
        'replaced_by',
        'attempts',
        'next_attempt_at',
        'last_status',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        'last_status' => 'integer',
    ];

    /**
     * 通知の本文(backendへ送る項目のみ)。replaced_by は replaced のときだけ含める。
     *
     * @return array{integration_id: string, reason: string, owner_email: string, replaced_by?: string}
     */
    public function toNotice(): array
    {
        $notice = [
            'integration_id' => (string) $this->integration_id,
            'reason' => (string) $this->reason,
            'owner_email' => (string) $this->owner_email,
        ];

        if ($this->reason === IntegrationRevocationNotifier::REASON_REPLACED && $this->replaced_by !== null) {
            $notice['replaced_by'] = (string) $this->replaced_by;
        }

        return $notice;
    }
}
