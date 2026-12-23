<?php

namespace App\Domain\AuthenticationKey\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 無効化した認証キーを有効に戻す(changeset 20261224-auth-key-disable-enable-delete 決定3)。
 */
class AuthenticationKeyEnabled extends ShouldBeStored
{
    public function __construct(
        public readonly string $enabledByUserId,
        public readonly string $enabledAt,
    ) {}
}
