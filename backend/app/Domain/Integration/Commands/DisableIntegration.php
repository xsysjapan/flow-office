<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 連携を無効化する(有効化で戻せる。トークンは残す)。
 */
class DisableIntegration implements Command
{
    public function __construct(
        public readonly string $integrationId,
        public readonly string $disabledByUserId,
    ) {}
}
