<?php

namespace App\Models;

/**
 * authentication_keys.status。docs/24-usecases-authentication-keys.md参照。
 * 有効(active)と無効(disabled)の2値。削除は状態ではなく`deleted_at`(論理削除)で表す
 * (changeset 20261224-auth-key-disable-enable-delete 決定1)。
 */
final class AuthenticationKeyStatus
{
    public const ACTIVE = 'active';

    public const DISABLED = 'disabled';

    /**
     * 旧データの'suspended'(廃止済みの一時停止)は無効(disabled)として扱う(決定8)。
     */
    public static function normalize(string $status): string
    {
        return $status === self::ACTIVE ? self::ACTIVE : self::DISABLED;
    }
}
