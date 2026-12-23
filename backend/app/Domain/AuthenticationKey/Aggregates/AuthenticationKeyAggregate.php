<?php

namespace App\Domain\AuthenticationKey\Aggregates;

use App\Domain\AuthenticationKey\Events\AuthenticationKeyDeleted;
use App\Domain\AuthenticationKey\Events\AuthenticationKeyDisabled;
use App\Domain\AuthenticationKey\Events\AuthenticationKeyEnabled;
use App\Domain\AuthenticationKey\Events\AuthenticationKeyIssued;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Models\AuthenticationKeyStatus;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * authentication_key集約。主キーがコマンド側生成のUUID(このAggregateRootのuuid =
 * authentication_keys.id)のため、行の新規作成自体もAuthenticationKeyProjectorに委ねられる
 * (docs/29-event-sourcing-framework-migration.md参照)。
 *
 * 状態: 有効(active)・無効(disabled)と、削除済みか。無効化・有効化・削除は、既に同じ状態なら
 * 何も記録しない(冪等)。削除済みへの無効化・有効化・削除は DomainRuleException で拒否する
 * (changeset 20261224-auth-key-disable-enable-delete 決定3)。
 * 同じ値の有効な行との重複判定は、DBを見るためHandler(EnableAuthenticationKeyHandler)が行う。
 */
class AuthenticationKeyAggregate extends AggregateRoot
{
    private string $status = AuthenticationKeyStatus::ACTIVE;

    private bool $deleted = false;

    public function issue(
        string $userId,
        string $keyType,
        string $displayName,
        string $keyHash,
        ?string $validFrom,
        ?string $validUntil,
        ?array $metadata,
        string $registeredByUserId,
        string $registeredAt,
    ): self {
        $this->recordThat(new AuthenticationKeyIssued(
            userId: $userId,
            keyType: $keyType,
            displayName: $displayName,
            keyHash: $keyHash,
            validFrom: $validFrom,
            validUntil: $validUntil,
            metadata: $metadata,
            registeredByUserId: $registeredByUserId,
            registeredAt: $registeredAt,
        ));

        return $this;
    }

    public function disable(string $disabledByUserId, string $disabledAt): self
    {
        $this->assertNotDeleted('削除済みの認証キーは無効化できません。');

        if ($this->status === AuthenticationKeyStatus::DISABLED) {
            return $this;
        }

        $this->recordThat(new AuthenticationKeyDisabled(
            disabledByUserId: $disabledByUserId,
            disabledAt: $disabledAt,
        ));

        return $this;
    }

    public function enable(string $enabledByUserId, string $enabledAt): self
    {
        $this->assertNotDeleted('削除済みの認証キーは有効化できません。新しく登録してください。');

        if ($this->status === AuthenticationKeyStatus::ACTIVE) {
            return $this;
        }

        $this->recordThat(new AuthenticationKeyEnabled(
            enabledByUserId: $enabledByUserId,
            enabledAt: $enabledAt,
        ));

        return $this;
    }

    public function delete(string $deletedByUserId, string $deletedAt): self
    {
        $this->assertNotDeleted('削除済みの認証キーは削除できません。');

        $this->recordThat(new AuthenticationKeyDeleted(
            deletedByUserId: $deletedByUserId,
            deletedAt: $deletedAt,
        ));

        return $this;
    }

    protected function applyAuthenticationKeyIssued(AuthenticationKeyIssued $event): void
    {
        $this->status = AuthenticationKeyStatus::ACTIVE;
    }

    protected function applyAuthenticationKeyDisabled(AuthenticationKeyDisabled $event): void
    {
        $this->status = AuthenticationKeyStatus::DISABLED;
    }

    protected function applyAuthenticationKeyEnabled(AuthenticationKeyEnabled $event): void
    {
        $this->status = AuthenticationKeyStatus::ACTIVE;
    }

    protected function applyAuthenticationKeyDeleted(AuthenticationKeyDeleted $event): void
    {
        $this->deleted = true;
    }

    private function assertNotDeleted(string $message): void
    {
        if ($this->deleted) {
            throw new DomainRuleException($message);
        }
    }
}
