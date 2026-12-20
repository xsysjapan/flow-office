<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I005: 管理者がMCPクライアントの認定を解除する(冪等。未認定なら何もしない)。
 */
class UntrustMcpClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $untrustedByUserId,
    ) {}
}
