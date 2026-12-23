<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * application_integration.enabled。無効化した連携を有効に戻した(同じトークンでそのまま使える)。
 */
class ApplicationIntegrationEnabled extends ShouldBeStored
{
    public function __construct(
        public readonly string $enabledByUserId,
        public readonly string $enabledAt,
    ) {}
}
