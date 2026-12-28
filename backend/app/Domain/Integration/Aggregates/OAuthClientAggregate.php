<?php

namespace App\Domain\Integration\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Events\OAuthClientBlocked;
use App\Domain\Integration\Events\OAuthClientDeleted;
use App\Domain\Integration\Events\OAuthClientRecorded;
use App\Domain\Integration\Events\OAuthClientRefreshPolicyChanged;
use App\Domain\Integration\Events\OAuthClientRegistered;
use App\Domain\Integration\Events\OAuthClientTrusted;
use App\Domain\Integration\Events\OAuthClientUnblocked;
use App\Domain\Integration\Events\OAuthClientUntrusted;
use App\Domain\Integration\Events\OAuthClientUpdated;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use App\Domain\Integration\Support\OAuthClientTrustBasis;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * OAuth2クライアントの集約(docs/changesets/20261227-oauth-client-trust 仕様確定事項A)。単位はmcpが発番した`client_id`(このAggregateRootのuuid)。
 *
 * 状態は、信頼(`trusted`・根拠`trustBasis`)・ブロック(`blocked`。信頼とは別の軸)・リフレッシュトークンの更新方式(`refreshTokenPolicy`)。
 * - 記録(`record`): 記録済み(登録済みを含む)なら何もしない(冪等)。初期状態は呼び出し側(Handler)がルールの評価で決めて渡す。
 * - 信頼・信頼解除・ブロック・ブロック解除・リフレッシュトークンの更新方式の変更: 同じ状態への変更は何も記録しない(冪等)。削除済みへは DomainRuleException。
 *   未記録のクライアントへの操作は、Handlerが先に`record`を呼ぶ(記録と操作を1回の保存にする)。
 * - 保守(登録・変更・削除。docs/changesets/20261224-admin-oauth-client-management 決定9・R13): 削除後の登録・変更・信頼等はDomainRuleException。
 *   削除の2回目は何も記録しない(冪等)。OAuth2クライアントの正はmcp側(Passport)で、ここの名前は登録・変更時点の値。
 */
class OAuthClientAggregate extends AggregateRoot
{
    private bool $recorded = false;

    private bool $deleted = false;

    private bool $trusted = false;

    private string $trustBasis = OAuthClientTrustBasis::NONE;

    private bool $blocked = false;

    private string $refreshTokenPolicy = McpRefreshTokenPolicy::ROTATE;

    /** 分かっている最後の名前(削除イベントの名前に使う。分からなければ空文字)。 */
    private string $knownName = '';

    public function isRecorded(): bool
    {
        return $this->recorded;
    }

    public function isDeleted(): bool
    {
        return $this->deleted;
    }

    public function isTrusted(): bool
    {
        return $this->trusted;
    }

    public function isBlocked(): bool
    {
        return $this->blocked;
    }

    public function refreshTokenPolicy(): string
    {
        return $this->refreshTokenPolicy;
    }

    /**
     * DCRのクライアントをbackendが初めて知った事実と初期状態を記録する。記録済みなら何もしない(冪等)。
     *
     * @param  array<int, string>  $redirectUris
     * @param  array<int, string>  $ruleIds
     * @param  array<int, array{redirect_url: string, label: string}>  $ruleSnapshots
     */
    public function record(string $clientName, array $redirectUris, bool $trusted, string $trustBasis, array $ruleIds, array $ruleSnapshots, string $refreshTokenPolicy): self
    {
        $this->assertNotDeleted('このOAuth2クライアントは削除されているため、利用できません。');
        McpRefreshTokenPolicy::assertValid($refreshTokenPolicy);

        if ($this->recorded) {
            return $this;
        }

        $this->recordThat(new OAuthClientRecorded(
            clientId: $this->uuid(),
            clientName: $clientName,
            redirectUris: $redirectUris,
            trusted: $trusted,
            trustBasis: $trustBasis,
            ruleIds: $ruleIds,
            ruleSnapshots: $ruleSnapshots,
            refreshTokenPolicy: $refreshTokenPolicy,
        ));

        return $this;
    }

    /**
     * 管理画面からの登録(mcpが発番したclient_idに対して1回だけ記録する)。
     *
     * @param  array<int, string>  $redirectUris
     */
    public function register(string $clientName, array $redirectUris, bool $isConfidential, bool $trusted, string $refreshTokenPolicy, string $registeredByUserId, string $registeredByUserName, string $registeredAt): self
    {
        McpRefreshTokenPolicy::assertValid($refreshTokenPolicy);

        if ($this->recorded && ! $this->deleted) {
            throw new DomainRuleException('このOAuth2クライアントは既に登録されています。');
        }

        $this->recordThat(new OAuthClientRegistered(
            clientId: $this->uuid(),
            clientName: $clientName,
            redirectUris: $redirectUris,
            isConfidential: $isConfidential,
            trusted: $trusted,
            refreshTokenPolicy: $refreshTokenPolicy,
            registeredByUserId: $registeredByUserId,
            registeredByUserName: $registeredByUserName,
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
        $this->assertNotDeleted('このOAuth2クライアントは削除されているため、変更できません。');

        $this->recordThat(new OAuthClientUpdated(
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

        $this->recordThat(new OAuthClientDeleted(
            clientId: $this->uuid(),
            clientName: $this->knownName,
            deletedByUserId: $deletedByUserId,
        ));

        return $this;
    }

    public function trust(string $changedByUserId, string $changedByUserName): self
    {
        $this->assertNotDeleted('このOAuth2クライアントは削除されているため、信頼できません。');

        if ($this->trusted) {
            return $this;
        }

        $this->recordThat(new OAuthClientTrusted(
            clientId: $this->uuid(),
            trustBasis: OAuthClientTrustBasis::MANUAL,
            changedByUserId: $changedByUserId,
            changedByUserName: $changedByUserName,
        ));

        return $this;
    }

    public function untrust(string $changedByUserId, string $changedByUserName): self
    {
        $this->assertNotDeleted('このOAuth2クライアントは削除されているため、信頼を解除できません。');

        if (! $this->trusted) {
            return $this;
        }

        $this->recordThat(new OAuthClientUntrusted(
            clientId: $this->uuid(),
            trustBasis: OAuthClientTrustBasis::MANUAL,
            changedByUserId: $changedByUserId,
            changedByUserName: $changedByUserName,
        ));

        return $this;
    }

    public function block(string $changedByUserId, string $changedByUserName, ?string $note = null): self
    {
        $this->assertNotDeleted('このOAuth2クライアントは削除されているため、ブロックできません。');

        if ($this->blocked) {
            return $this;
        }

        $this->recordThat(new OAuthClientBlocked(
            clientId: $this->uuid(),
            changedByUserId: $changedByUserId,
            changedByUserName: $changedByUserName,
            note: $note,
        ));

        return $this;
    }

    public function unblock(string $changedByUserId, string $changedByUserName, ?string $note = null): self
    {
        $this->assertNotDeleted('このOAuth2クライアントは削除されているため、ブロックを解除できません。');

        if (! $this->blocked) {
            return $this;
        }

        $this->recordThat(new OAuthClientUnblocked(
            clientId: $this->uuid(),
            changedByUserId: $changedByUserId,
            changedByUserName: $changedByUserName,
            note: $note,
        ));

        return $this;
    }

    public function changeRefreshTokenPolicy(string $refreshTokenPolicy, string $changedByUserId, string $changedByUserName): self
    {
        McpRefreshTokenPolicy::assertValid($refreshTokenPolicy);
        $this->assertNotDeleted('このOAuth2クライアントは削除されているため、リフレッシュトークンの更新方式を変えられません。');

        if ($this->refreshTokenPolicy === $refreshTokenPolicy) {
            return $this;
        }

        $this->recordThat(new OAuthClientRefreshPolicyChanged(
            clientId: $this->uuid(),
            previousRefreshTokenPolicy: $this->refreshTokenPolicy,
            refreshTokenPolicy: $refreshTokenPolicy,
            changedByUserId: $changedByUserId,
            changedByUserName: $changedByUserName,
        ));

        return $this;
    }

    protected function applyOAuthClientRecorded(OAuthClientRecorded $event): void
    {
        $this->recorded = true;
        $this->trusted = $event->trusted;
        $this->trustBasis = $event->trustBasis;
        $this->refreshTokenPolicy = $event->refreshTokenPolicy;
        $this->knownName = $event->clientName;
    }

    protected function applyOAuthClientRegistered(OAuthClientRegistered $event): void
    {
        $this->recorded = true;
        $this->deleted = false;
        $this->trusted = $event->trusted;
        $this->trustBasis = $event->trusted ? OAuthClientTrustBasis::ADMIN_REGISTERED : OAuthClientTrustBasis::NONE;
        $this->refreshTokenPolicy = $event->refreshTokenPolicy;
        $this->knownName = $event->clientName;
    }

    protected function applyOAuthClientUpdated(OAuthClientUpdated $event): void
    {
        $this->knownName = $event->clientName;
    }

    protected function applyOAuthClientDeleted(OAuthClientDeleted $event): void
    {
        $this->deleted = true;
        $this->knownName = $event->clientName;
    }

    protected function applyOAuthClientTrusted(OAuthClientTrusted $event): void
    {
        $this->trusted = true;
        $this->trustBasis = $event->trustBasis;
    }

    protected function applyOAuthClientUntrusted(OAuthClientUntrusted $event): void
    {
        $this->trusted = false;
        $this->trustBasis = $event->trustBasis;
    }

    protected function applyOAuthClientBlocked(OAuthClientBlocked $event): void
    {
        $this->blocked = true;
    }

    protected function applyOAuthClientUnblocked(OAuthClientUnblocked $event): void
    {
        $this->blocked = false;
    }

    protected function applyOAuthClientRefreshPolicyChanged(OAuthClientRefreshPolicyChanged $event): void
    {
        $this->refreshTokenPolicy = $event->refreshTokenPolicy;
    }

    private function assertNotDeleted(string $message): void
    {
        if ($this->deleted) {
            throw new DomainRuleException($message);
        }
    }
}
