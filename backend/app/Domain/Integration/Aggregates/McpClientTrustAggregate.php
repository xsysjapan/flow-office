<?php

namespace App\Domain\Integration\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Events\McpClientTrusted;
use App\Domain\Integration\Events\McpClientTrustRequested;
use App\Domain\Integration\Events\McpClientUntrusted;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * MCPクライアントの認定(組織の決定)の集約。単位はMCPクライアントの`client_id`(このAggregateRootのuuid)。
 * 認定済みへの認定・未認定への解除は何も記録しない(冪等)。認定中の名前・接続先ホストは、解除イベントに引き継ぐ。
 * 認定の依頼(`mcp_client.trust_requested`)は状態を変えない(依頼の判定はHandlerが行う)。
 */
class McpClientTrustAggregate extends AggregateRoot
{
    private bool $trusted = false;

    private string $clientName = '';

    private string $redirectHost = '';

    public function isTrusted(): bool
    {
        return $this->trusted;
    }

    public function trust(string $clientName, string $redirectHost, string $trustedByUserId, string $trustedByUserName): self
    {
        if ($this->trusted) {
            return $this;
        }

        $this->recordThat(new McpClientTrusted(
            clientId: $this->uuid(),
            clientName: $clientName,
            redirectHost: $redirectHost,
            trustedByUserId: $trustedByUserId,
            trustedByUserName: $trustedByUserName,
        ));

        return $this;
    }

    public function requestTrust(string $clientName, string $redirectHost, string $requesterUserId, string $approverUserId, string $purpose): self
    {
        if ($this->trusted) {
            throw new DomainRuleException('このアプリは既に認定されています。');
        }

        $this->recordThat(new McpClientTrustRequested(
            clientId: $this->uuid(),
            clientName: $clientName,
            redirectHost: $redirectHost,
            requesterUserId: $requesterUserId,
            approverUserId: $approverUserId,
            purpose: $purpose,
        ));

        return $this;
    }

    public function untrust(string $untrustedByUserId, string $untrustedByUserName): self
    {
        if (! $this->trusted) {
            return $this;
        }

        $this->recordThat(new McpClientUntrusted(
            clientId: $this->uuid(),
            clientName: $this->clientName,
            redirectHost: $this->redirectHost,
            untrustedByUserId: $untrustedByUserId,
            untrustedByUserName: $untrustedByUserName,
        ));

        return $this;
    }

    protected function applyMcpClientTrusted(McpClientTrusted $event): void
    {
        $this->trusted = true;
        $this->clientName = $event->clientName;
        $this->redirectHost = $event->redirectHost;
    }

    protected function applyMcpClientUntrusted(McpClientUntrusted $event): void
    {
        $this->trusted = false;
    }
}
