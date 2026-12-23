<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I005: 管理者がMCPクライアントの認定を解除する(冪等。未認定なら何もしない)。
 *
 * `viaReactor=true`は、OAuth2クライアントの削除(`mcp_client.deleted`)をReactorが受けて発行する場合に使う。
 * その場合は`mcp_client.trust`を要求しない(`mcp_client.manage`だけで削除できるため。決定R3)。
 */
class UntrustMcpClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $untrustedByUserId,
        public readonly bool $viaReactor = false,
    ) {}
}
