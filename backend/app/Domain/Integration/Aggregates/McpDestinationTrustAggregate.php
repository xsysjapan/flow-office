<?php

namespace App\Domain\Integration\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Events\McpDestinationRefreshPolicyChanged;
use App\Domain\Integration\Events\McpDestinationTrusted;
use App\Domain\Integration\Events\McpDestinationUntrusted;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 認定した接続先(リダイレクトURI)の集約(docs/changesets/20261227-trusted-destination 決定1・決定2)。
 * 単位は接続先のキー(`McpDestinationUri::destinationId`。このAggregateRootのuuid)。
 *
 * - 認定: 認定済みへの再認定は何も記録しない(冪等。設定は上書きしない)。
 * - 解除: 未認定への解除は何も記録しない(冪等。422にしない)。
 * - 更新の扱いの変更: 未認定は DomainRuleException(422)。同じ値への変更は何も記録しない。
 */
class McpDestinationTrustAggregate extends AggregateRoot
{
    private bool $trusted = false;

    private string $redirectUri = '';

    private string $label = '';

    private string $refreshTokenPolicy = McpRefreshTokenPolicy::ROTATE;

    public function isTrusted(): bool
    {
        return $this->trusted;
    }

    public function trust(string $redirectUri, string $label, string $refreshTokenPolicy, string $trustedByUserId, string $trustedByUserName): self
    {
        McpRefreshTokenPolicy::assertValid($refreshTokenPolicy);

        if ($this->trusted) {
            return $this;
        }

        $this->recordThat(new McpDestinationTrusted(
            destinationId: $this->uuid(),
            redirectUri: $redirectUri,
            label: $label,
            refreshTokenPolicy: $refreshTokenPolicy,
            trustedByUserId: $trustedByUserId,
            trustedByUserName: $trustedByUserName,
        ));

        return $this;
    }

    public function untrust(string $untrustedByUserId, string $untrustedByUserName): self
    {
        if (! $this->trusted) {
            return $this;
        }

        $this->recordThat(new McpDestinationUntrusted(
            destinationId: $this->uuid(),
            redirectUri: $this->redirectUri,
            label: $this->label,
            untrustedByUserId: $untrustedByUserId,
            untrustedByUserName: $untrustedByUserName,
        ));

        return $this;
    }

    public function changeRefreshTokenPolicy(string $refreshTokenPolicy, string $changedByUserId, string $changedByUserName): self
    {
        McpRefreshTokenPolicy::assertValid($refreshTokenPolicy);

        if (! $this->trusted) {
            throw new DomainRuleException('この接続先は認定されていないため、更新の扱いを変えられません。');
        }

        if ($this->refreshTokenPolicy === $refreshTokenPolicy) {
            return $this;
        }

        $this->recordThat(new McpDestinationRefreshPolicyChanged(
            destinationId: $this->uuid(),
            redirectUri: $this->redirectUri,
            label: $this->label,
            previousRefreshTokenPolicy: $this->refreshTokenPolicy,
            refreshTokenPolicy: $refreshTokenPolicy,
            changedByUserId: $changedByUserId,
            changedByUserName: $changedByUserName,
        ));

        return $this;
    }

    protected function applyMcpDestinationTrusted(McpDestinationTrusted $event): void
    {
        $this->trusted = true;
        $this->redirectUri = $event->redirectUri;
        $this->label = $event->label;
        $this->refreshTokenPolicy = $event->refreshTokenPolicy;
    }

    protected function applyMcpDestinationUntrusted(McpDestinationUntrusted $event): void
    {
        $this->trusted = false;
    }

    protected function applyMcpDestinationRefreshPolicyChanged(McpDestinationRefreshPolicyChanged $event): void
    {
        $this->refreshTokenPolicy = $event->refreshTokenPolicy;
    }
}
