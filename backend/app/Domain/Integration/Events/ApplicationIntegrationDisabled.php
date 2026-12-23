<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * application_integration.disabled。連携を無効化した(トークンは残る。無効な間は連携トークンでのAPI呼び出しを403で拒否する)。
 */
class ApplicationIntegrationDisabled extends ShouldBeStored
{
    public function __construct(
        public readonly string $disabledByUserId,
        public readonly string $disabledAt,
    ) {}
}
