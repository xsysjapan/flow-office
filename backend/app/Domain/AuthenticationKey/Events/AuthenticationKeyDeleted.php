<?php

namespace App\Domain\AuthenticationKey\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 認証キーの論理削除。AuthenticationKeyProjectorがauthentication_keys.deleted_atを設定する。
 * 物理削除はしない(監査証跡は stored_events に残す)。
 */
class AuthenticationKeyDeleted extends ShouldBeStored
{
    public function __construct(
        public readonly string $deletedByUserId,
        public readonly string $deletedAt,
    ) {}
}
