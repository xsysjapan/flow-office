<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I005(接続先): 管理者が接続先の認定を解除する(冪等。未認定なら何もしない・422にしない)。
 */
class UntrustMcpDestination implements Command
{
    public function __construct(
        public readonly string $destinationId,
        public readonly string $untrustedByUserId,
    ) {}
}
