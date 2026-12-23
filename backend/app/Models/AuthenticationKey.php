<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 認証キー(docs/24-usecases-authentication-keys.md)。NFCカードのUID・生体認証端末の
 * 外部利用者ID・QR・FIDO等をユーザーに紐付ける。生の値は保存せず`key_hash`のみ保存する
 * (CLAUDE.mdの設計原則12、生体情報そのものを保存しない)。
 *
 * 削除は論理削除(`deleted_at`)で、SoftDeletesは使わない。利用者向けの一覧・身元解決は
 * `whereNull('deleted_at')`で明示的に除外する(changeset 20261224-auth-key-disable-enable-delete 決定5・7)。
 *
 * 主キーはUUID(HasUuids)。AuthenticationKeyAggregateが発番し、行の新規作成含めて
 * AuthenticationKeyProjectorがstored_eventsから作成・更新する
 * (docs/29-event-sourcing-framework-migration.md参照)。
 */
#[Fillable([
    'id', 'user_id', 'key_type', 'display_name', 'key_hash', 'status', 'valid_from', 'valid_until',
    'metadata_json', 'registered_by_user_id', 'registered_at', 'disabled_at', 'deleted_at',
])]
class AuthenticationKey extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
            'metadata_json' => 'array',
            'registered_at' => 'datetime',
            'disabled_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<AuthenticationKeyDeviceRule, $this>
     */
    public function deviceRules(): HasMany
    {
        return $this->hasMany(AuthenticationKeyDeviceRule::class);
    }

    public function isUsableNow(): bool
    {
        if ($this->status !== AuthenticationKeyStatus::ACTIVE) {
            return false;
        }

        $now = now();
        if ($this->valid_from !== null && $now->lt($this->valid_from)) {
            return false;
        }

        if ($this->valid_until !== null && $now->gt($this->valid_until)) {
            return false;
        }

        return true;
    }

    /**
     * docs/16-database-schema.md「authentication_key_device_rules」: ルールが1件も
     * 無ければ制限なし(全端末・全事業所で利用可能)。ルールが1件でもあれば、この端末
     * (または所属事業所)に一致するルールが無い限り拒否する(default-deny)。
     * device_id/site_idが共にnullのルールは、特定の端末・事業所を問わない全体ルールとして扱う。
     */
    public function isUsableOnDevice(?string $deviceId): bool
    {
        $rules = $this->deviceRules;
        if ($rules->isEmpty()) {
            return true;
        }

        $siteId = $deviceId !== null ? Device::query()->find($deviceId)?->site_id : null;

        $matching = $rules->filter(function (AuthenticationKeyDeviceRule $rule) use ($deviceId, $siteId) {
            if ($rule->device_id === null && $rule->site_id === null) {
                return true;
            }
            if ($rule->device_id !== null && $rule->device_id === $deviceId) {
                return true;
            }

            return $rule->site_id !== null && $siteId !== null && $rule->site_id === $siteId;
        });

        if ($matching->isEmpty()) {
            return false;
        }

        return ! $matching->contains(fn (AuthenticationKeyDeviceRule $rule) => ! $rule->allows_use);
    }
}
