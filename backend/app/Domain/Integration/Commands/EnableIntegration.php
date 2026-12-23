<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 無効化した連携を有効に戻す。
 */
class EnableIntegration implements Command
{
    public function __construct(
        public readonly string $integrationId,
        public readonly string $enabledByUserId,
    ) {}
}
