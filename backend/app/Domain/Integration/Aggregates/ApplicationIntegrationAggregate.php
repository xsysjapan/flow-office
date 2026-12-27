<?php

namespace App\Domain\Integration\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Events\ApplicationIntegrationDisabled;
use App\Domain\Integration\Events\ApplicationIntegrationEnabled;
use App\Domain\Integration\Events\ApplicationIntegrationRegistered;
use App\Domain\Integration\Events\ApplicationIntegrationRevoked;
use App\Domain\Integration\Events\ApplicationIntegrationScopesChanged;
use App\Domain\Integration\Events\ApplicationIntegrationTokenReissued;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use InvalidArgumentException;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * application_integration集約。主キーがコマンド側生成のUUID(このAggregateRootのuuid =
 * application_integrations.id)のため、行の新規作成自体もIntegrationProjectorに委ねられる
 * (docs/29-event-sourcing-framework-migration.md参照)。
 *
 * 状態: 有効(active)・無効(disabled)・削除(revoked。内部名は失効)。無効化・有効化は元に戻せる。
 * 削除(revoke)は有効・無効のどちらからもできる。削除済みへの無効化・有効化は DomainRuleException で拒否する
 * (changeset 20261224-integration-disable-enable-delete 決定3)。
 */
class ApplicationIntegrationAggregate extends AggregateRoot
{
    private string $status = 'active';

    /** 停止の理由。停止していない行・旧イベント由来の停止はnull。 */
    private ?string $revokedReason = null;

    /** @var array<int, string> */
    private array $scopes = [];

    private ?string $ownerUserId = null;

    private ?string $clientType = null;

    /** MCP連携の署名のclient_id。旧イベント・個人トークンはnull。 */
    private ?string $clientId = null;

    /** MCP連携の署名のverified。旧イベント・個人トークンはnull。 */
    private ?bool $isClientVerified = null;

    /** MCP連携がクライアントの要求した範囲。旧イベント・個人トークンはnull。 */
    private ?array $claimScopes = null;

    /** MCP連携の署名のredirect_uris(接続先の記録)。旧イベント・個人トークンはnull。 */
    private ?array $redirectUris = null;

    public function status(): string
    {
        return $this->status;
    }

    public function revokedReason(): ?string
    {
        return $this->revokedReason;
    }

    /**
     * @return array<int, string>
     */
    public function scopes(): array
    {
        return $this->scopes;
    }

    public function ownerUserId(): ?string
    {
        return $this->ownerUserId;
    }

    public function clientType(): ?string
    {
        return $this->clientType;
    }

    public function clientId(): ?string
    {
        return $this->clientId;
    }

    public function isClientVerified(): ?bool
    {
        return $this->isClientVerified;
    }

    /**
     * @return array<int, string>|null
     */
    public function claimScopes(): ?array
    {
        return $this->claimScopes;
    }

    /**
     * @return array<int, string>|null
     */
    public function redirectUris(): ?array
    {
        return $this->redirectUris;
    }

    /**
     * @param  array<int, string>  $scopes
     * @param  array<int, string>|null  $claimScopes
     */
    public function register(
        string $ownerType,
        string $ownerUserId,
        string $clientType,
        string $clientName,
        ?string $purpose,
        int $personalAccessTokenId,
        array $scopes,
        string $registeredByUserId,
        ?string $operationRoute = null,
        ?string $clientId = null,
        ?bool $isClientVerified = null,
        ?array $claimScopes = null,
        ?array $redirectUris = null,
    ): self {
        $this->recordThat(new ApplicationIntegrationRegistered(
            ownerType: $ownerType,
            ownerUserId: $ownerUserId,
            clientType: $clientType,
            clientName: $clientName,
            purpose: $purpose,
            personalAccessTokenId: $personalAccessTokenId,
            scopes: $scopes,
            registeredByUserId: $registeredByUserId,
            operationRoute: $operationRoute,
            clientId: $clientId,
            isClientVerified: $isClientVerified,
            claimScopes: $claimScopes,
            redirectUris: $redirectUris,
        ));

        return $this;
    }

    /**
     * 許可する操作(スコープ)を変更する。`$scopes`は変更後の全体(正規化・検証は呼び出し側のHandlerで済ませる)。
     *
     * @param  array<int, string>  $scopes
     */
    public function changeScopes(array $scopes, string $changedByUserId, ?string $operationRoute = null): self
    {
        $this->recordThat(new ApplicationIntegrationScopesChanged(
            previousScopes: $this->scopes,
            scopes: $scopes,
            changedByUserId: $changedByUserId,
            operationRoute: $operationRoute,
        ));

        return $this;
    }

    public function reissueToken(int $personalAccessTokenId, string $reissuedByUserId): self
    {
        $this->recordThat(new ApplicationIntegrationTokenReissued(
            personalAccessTokenId: $personalAccessTokenId,
            reissuedByUserId: $reissuedByUserId,
        ));

        return $this;
    }

    /**
     * 連携を無効化する(トークンは残す。無効な間は連携トークンでのAPI呼び出しが拒否される)。
     * 既に無効なら何も記録しない(冪等)。削除済みへの無効化は拒否する。
     */
    public function disable(string $disabledByUserId, string $disabledAt): self
    {
        $this->assertNotRevoked('削除済みの連携は無効化できません。');

        if ($this->status === 'disabled') {
            return $this;
        }

        $this->recordThat(new ApplicationIntegrationDisabled(
            disabledByUserId: $disabledByUserId,
            disabledAt: $disabledAt,
        ));

        return $this;
    }

    /**
     * 連携を有効化する(無効化の取り消し。同じトークンでそのまま使える)。既に有効なら何も記録しない(冪等)。
     * 削除済みへの有効化は拒否する。
     */
    public function enable(string $enabledByUserId, string $enabledAt): self
    {
        $this->assertNotRevoked('削除済みの連携は有効化できません。新しく連携してください。');

        if ($this->status === 'active') {
            return $this;
        }

        $this->recordThat(new ApplicationIntegrationEnabled(
            enabledByUserId: $enabledByUserId,
            enabledAt: $enabledAt,
        ));

        return $this;
    }

    /**
     * 連携を停止(削除。内部名は失効)する。有効・無効のどちらからでもできる。
     * 既に停止済みなら何も記録しない(冪等。二重の停止を`application_integration.revoked`に残さない)。
     */
    public function revoke(string $revokedByUserId, string $reason): self
    {
        if ($this->status === 'revoked') {
            return $this;
        }

        if (! in_array($reason, IntegrationRevocationReason::values(), true)) {
            throw new InvalidArgumentException("未知の停止の理由です: {$reason}");
        }

        $this->recordThat(new ApplicationIntegrationRevoked(
            revokedByUserId: $revokedByUserId,
            reason: $reason,
        ));

        return $this;
    }

    protected function applyApplicationIntegrationRegistered(ApplicationIntegrationRegistered $event): void
    {
        $this->status = 'active';
        $this->scopes = $event->scopes;
        $this->ownerUserId = $event->ownerUserId;
        $this->clientType = $event->clientType;
        $this->clientId = $event->clientId;
        $this->isClientVerified = $event->isClientVerified;
        $this->claimScopes = $event->claimScopes;
        $this->redirectUris = $event->redirectUris;
    }

    protected function applyApplicationIntegrationScopesChanged(ApplicationIntegrationScopesChanged $event): void
    {
        $this->scopes = $event->scopes;
    }

    protected function applyApplicationIntegrationRevoked(ApplicationIntegrationRevoked $event): void
    {
        $this->status = 'revoked';
        $this->revokedReason = $event->reason;
    }

    protected function applyApplicationIntegrationDisabled(ApplicationIntegrationDisabled $event): void
    {
        $this->status = 'disabled';
    }

    protected function applyApplicationIntegrationEnabled(ApplicationIntegrationEnabled $event): void
    {
        $this->status = 'active';
    }

    private function assertNotRevoked(string $message): void
    {
        if ($this->status === 'revoked') {
            throw new DomainRuleException($message);
        }
    }
}
