<?php

namespace App\Domain\Integration\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Events\McpClientDeleted;
use App\Domain\Integration\Events\McpClientRegistered;
use App\Domain\Integration\Events\McpClientTrusted;
use App\Domain\Integration\Events\McpClientTrustRequested;
use App\Domain\Integration\Events\McpClientUntrusted;
use App\Domain\Integration\Events\McpClientUpdated;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * MCPクライアント(OAuth2クライアント)の集約。単位はMCPクライアントの`client_id`(このAggregateRootのuuid)。
 *
 * - 認定(組織の決定): 認定済みへの認定・未認定への解除は何も記録しない(冪等)。認定中の名前・接続先ホストは、解除イベントに引き継ぐ。
 *   認定の依頼(`mcp_client.trust_requested`)は状態を変えない(依頼の判定はHandlerが行う)。
 * - 保守(登録・変更・削除。docs/changesets/20261224-admin-oauth-client-management 決定9・R13): 同じ集約に足す。
 *   削除後の認定・変更はDomainRuleException。削除の2回目は何も記録しない(冪等)。
 *   OAuth2クライアントの正はmcp側(Passport)で、ここの名前は登録・変更時点の値(認定の名前は認定時点のまま追随しない)。
 */
class McpClientTrustAggregate extends AggregateRoot
{
    private bool $trusted = false;

    private string $clientName = '';

    private string $redirectHost = '';

    /** 登録・変更・認定で最後に分かっている名前(削除イベントの名前に使う。分からなければ空文字)。 */
    private string $knownName = '';

    private bool $registered = false;

    private bool $deleted = false;

    public function isTrusted(): bool
    {
        return $this->trusted;
    }

    public function isRegistered(): bool
    {
        return $this->registered;
    }

    public function isDeleted(): bool
    {
        return $this->deleted;
    }

    /**
     * 管理画面からの登録(mcpが発番したclient_idに対して1回だけ記録する)。
     *
     * @param  array<int, string>  $redirectUris
     */
    public function register(string $clientName, array $redirectUris, bool $isConfidential, bool $certify, string $registeredByUserId, string $registeredAt): self
    {
        if ($this->registered && ! $this->deleted) {
            throw new DomainRuleException('このアプリは既に登録されています。');
        }

        $this->recordThat(new McpClientRegistered(
            clientId: $this->uuid(),
            clientName: $clientName,
            redirectUris: $redirectUris,
            isConfidential: $isConfidential,
            certify: $certify,
            registeredByUserId: $registeredByUserId,
            registeredAt: $registeredAt,
        ));

        return $this;
    }

    /**
     * 名前とredirect URIの変更。削除済みのクライアントは変更できない。
     *
     * @param  array<int, string>  $redirectUris
     */
    public function update(string $clientName, array $redirectUris, string $updatedByUserId): self
    {
        if ($this->deleted) {
            throw new DomainRuleException('このアプリは削除されているため、変更できません。');
        }

        $this->recordThat(new McpClientUpdated(
            clientId: $this->uuid(),
            clientName: $clientName,
            redirectUris: $redirectUris,
            updatedByUserId: $updatedByUserId,
        ));

        return $this;
    }

    /**
     * 削除。2回目以降は何も記録しない(冪等)。名前は分かっている最後の名前(不明なら空文字)。
     */
    public function delete(string $deletedByUserId): self
    {
        if ($this->deleted) {
            return $this;
        }

        $this->recordThat(new McpClientDeleted(
            clientId: $this->uuid(),
            clientName: $this->knownName,
            deletedByUserId: $deletedByUserId,
        ));

        return $this;
    }

    /**
     * @param  array<int, string>|null  $redirectUris  認定するクライアントのredirect URI(接続先の認定の元。nullは記録なし)
     */
    public function trust(string $clientName, string $redirectHost, string $trustedByUserId, string $trustedByUserName, ?array $redirectUris = null): self
    {
        if ($this->deleted) {
            throw new DomainRuleException('このアプリは削除されているため、認定できません。');
        }

        if ($this->trusted) {
            return $this;
        }

        $this->recordThat(new McpClientTrusted(
            clientId: $this->uuid(),
            clientName: $clientName,
            redirectHost: $redirectHost,
            trustedByUserId: $trustedByUserId,
            trustedByUserName: $trustedByUserName,
            redirectUris: $redirectUris,
        ));

        return $this;
    }

    /**
     * @param  array<int, string>|null  $redirectUris
     */
    public function requestTrust(string $clientName, string $redirectHost, string $requesterUserId, string $approverUserId, string $purpose, ?array $redirectUris = null): self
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
            redirectUris: $redirectUris,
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

    protected function applyMcpClientRegistered(McpClientRegistered $event): void
    {
        $this->registered = true;
        $this->deleted = false;
        $this->knownName = $event->clientName;
    }

    protected function applyMcpClientUpdated(McpClientUpdated $event): void
    {
        $this->knownName = $event->clientName;
    }

    protected function applyMcpClientDeleted(McpClientDeleted $event): void
    {
        $this->deleted = true;
        $this->knownName = $event->clientName;
    }

    protected function applyMcpClientTrusted(McpClientTrusted $event): void
    {
        $this->trusted = true;
        $this->clientName = $event->clientName;
        $this->redirectHost = $event->redirectHost;
        $this->knownName = $event->clientName;
    }

    protected function applyMcpClientUntrusted(McpClientUntrusted $event): void
    {
        $this->trusted = false;
    }
}
