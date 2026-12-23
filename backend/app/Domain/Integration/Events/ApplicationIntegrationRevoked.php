<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

class ApplicationIntegrationRevoked extends ShouldBeStored
{
    /**
     * `reason`は停止の理由(`IntegrationRevocationReason`)。旧イベントには無い(null。履歴の表示では案内を出さない)。
     */
    public function __construct(
        public readonly string $revokedByUserId,
        public readonly ?string $reason = null,
    ) {}
}
