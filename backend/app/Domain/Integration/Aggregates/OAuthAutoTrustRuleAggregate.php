<?php

namespace App\Domain\Integration\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Events\OAuthAutoTrustRuleDeleted;
use App\Domain\Integration\Events\OAuthAutoTrustRuleInitialStateChanged;
use App\Domain\Integration\Events\OAuthAutoTrustRuleRegistered;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 自動信頼ルール(リダイレクトURLごとの初期設定。docs/changesets/20261227-oauth-client-trust 仕様確定事項B.5)の集約。
 * 単位は正規化したURLのUUIDv5(`OAuthRedirectUrl::ruleId`。このAggregateRootのuuid)。1URL=1ルール。
 *
 * - 登録(`register`): 登録済み(削除されていない)なら DomainRuleException(管理者の登録で422)。自動作成は`registerIfAbsent`(あれば何もしない)。
 *   削除後の再登録はできる(同じキーを再利用する)。
 * - 初期設定の変更: 同じ値なら何も記録しない(冪等)。ルールが無い(未登録・削除済み)は DomainRuleException。
 * - 削除: ルールが無いなら DomainRuleException。
 */
class OAuthAutoTrustRuleAggregate extends AggregateRoot
{
    private bool $exists = false;

    private string $redirectUrl = '';

    private bool $initialTrusted = false;

    private string $initialRefreshTokenPolicy = McpRefreshTokenPolicy::ROTATE;

    public function exists(): bool
    {
        return $this->exists;
    }

    public function initialTrusted(): bool
    {
        return $this->initialTrusted;
    }

    public function initialRefreshTokenPolicy(): string
    {
        return $this->initialRefreshTokenPolicy;
    }

    /**
     * 管理者の登録。すでにあるURL(自動作成を含む)は DomainRuleException。
     */
    public function register(string $redirectUrl, string $label, bool $initialTrusted, string $initialRefreshTokenPolicy, string $createdByUserId, string $createdByUserName): self
    {
        McpRefreshTokenPolicy::assertValid($initialRefreshTokenPolicy);

        if ($this->exists) {
            throw new DomainRuleException('このリダイレクトURLの自動信頼ルールは既にあります。一覧で初期設定を変えてください。');
        }

        $this->recordThat(new OAuthAutoTrustRuleRegistered(
            ruleId: $this->uuid(),
            redirectUrl: $redirectUrl,
            label: $label,
            initialTrusted: $initialTrusted,
            initialRefreshTokenPolicy: $initialRefreshTokenPolicy,
            source: 'admin',
            createdByUserId: $createdByUserId,
            createdByUserName: $createdByUserName,
        ));

        return $this;
    }

    /**
     * 新しいURLの自動作成(システム。初期の信頼=未信頼・リフレッシュトークンの更新方式=毎回更新)。すでにあるなら何も記録しない(冪等)。
     */
    public function registerIfAbsent(string $redirectUrl, string $label, string $firstClientId): self
    {
        if ($this->exists) {
            return $this;
        }

        $this->recordThat(new OAuthAutoTrustRuleRegistered(
            ruleId: $this->uuid(),
            redirectUrl: $redirectUrl,
            label: $label,
            initialTrusted: false,
            initialRefreshTokenPolicy: McpRefreshTokenPolicy::ROTATE,
            source: 'auto',
            firstClientId: $firstClientId,
        ));

        return $this;
    }

    public function changeInitialState(bool $initialTrusted, string $initialRefreshTokenPolicy, string $changedByUserId, string $changedByUserName): self
    {
        McpRefreshTokenPolicy::assertValid($initialRefreshTokenPolicy);
        $this->assertExists('この自動信頼ルールは見つかりません。');

        if ($this->initialTrusted === $initialTrusted && $this->initialRefreshTokenPolicy === $initialRefreshTokenPolicy) {
            return $this;
        }

        $this->recordThat(new OAuthAutoTrustRuleInitialStateChanged(
            ruleId: $this->uuid(),
            previousInitialTrusted: $this->initialTrusted,
            previousInitialRefreshTokenPolicy: $this->initialRefreshTokenPolicy,
            initialTrusted: $initialTrusted,
            initialRefreshTokenPolicy: $initialRefreshTokenPolicy,
            changedByUserId: $changedByUserId,
            changedByUserName: $changedByUserName,
        ));

        return $this;
    }

    public function delete(string $deletedByUserId, string $deletedByUserName): self
    {
        $this->assertExists('この自動信頼ルールは見つかりません。');

        $this->recordThat(new OAuthAutoTrustRuleDeleted(
            ruleId: $this->uuid(),
            redirectUrl: $this->redirectUrl,
            deletedByUserId: $deletedByUserId,
            deletedByUserName: $deletedByUserName,
        ));

        return $this;
    }

    protected function applyOAuthAutoTrustRuleRegistered(OAuthAutoTrustRuleRegistered $event): void
    {
        $this->exists = true;
        $this->redirectUrl = $event->redirectUrl;
        $this->initialTrusted = $event->initialTrusted;
        $this->initialRefreshTokenPolicy = $event->initialRefreshTokenPolicy;
    }

    protected function applyOAuthAutoTrustRuleInitialStateChanged(OAuthAutoTrustRuleInitialStateChanged $event): void
    {
        $this->initialTrusted = $event->initialTrusted;
        $this->initialRefreshTokenPolicy = $event->initialRefreshTokenPolicy;
    }

    protected function applyOAuthAutoTrustRuleDeleted(OAuthAutoTrustRuleDeleted $event): void
    {
        $this->exists = false;
    }

    private function assertExists(string $message): void
    {
        if (! $this->exists) {
            throw new DomainRuleException($message);
        }
    }
}
