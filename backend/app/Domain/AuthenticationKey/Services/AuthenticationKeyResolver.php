<?php

namespace App\Domain\AuthenticationKey\Services;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Models\AuthenticationKey;
use App\Models\AuthenticationKeyStatus;

/**
 * docs/24-usecases-authentication-keys.md「打刻時の身元解決」。打刻元(端末)から受け取った
 * 認証キーの生値をハッシュ化し、有効な認証キーから対象社員を特定する。
 */
class AuthenticationKeyResolver
{
    public function __construct(private readonly AuthenticationKeyHasher $hasher) {}

    public function resolve(string $rawKeyValue, ?string $deviceId): AuthenticationKey
    {
        $keyHash = $this->hasher->hash($rawKeyValue);

        // 削除済みの行は身元解決に使わない(changeset 20261224-auth-key-disable-enable-delete 決定7)。
        // 同じ値の無効な行と有効な行が併存するときは有効な行を選ぶ(決定: 身元解決は有効な行を優先する)。
        // 有効な行が無ければ無効な行を返し、「無効化されているか…」のエラーにする。
        $candidates = AuthenticationKey::query()
            ->where('key_hash', $keyHash)
            ->whereNull('deleted_at')
            ->with('deviceRules')
            ->get();

        $key = $candidates->first(fn (AuthenticationKey $candidate) => $candidate->status === AuthenticationKeyStatus::ACTIVE)
            ?? $candidates->first();

        if ($key === null) {
            throw new DomainRuleException('未登録の認証キーです。');
        }

        if (! $key->isUsableNow()) {
            throw new DomainRuleException('この認証キーは無効化されているか、有効期間外です。');
        }

        if (! $key->isUsableOnDevice($deviceId)) {
            throw new DomainRuleException('この端末ではこの認証キーを利用できません。');
        }

        return $key;
    }
}
