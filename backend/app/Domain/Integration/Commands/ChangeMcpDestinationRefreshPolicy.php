<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I005(接続先): 認定済みの接続先のリフレッシュトークンの扱い(`rotate`・`reuse`)を変える。同じ値なら何もしない。未認定は422。
 */
class ChangeMcpDestinationRefreshPolicy implements Command
{
    public function __construct(
        public readonly string $destinationId,
        public readonly string $refreshTokenPolicy,
        public readonly string $changedByUserId,
    ) {}
}
