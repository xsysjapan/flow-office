<?php

namespace App\Domain\Integration\Support;

use Carbon\CarbonInterface;

/**
 * OAuth2クライアントの状態(画面・APIに出す1つの形。`ApplicationClientTrustPolicy::stateOf`の戻り値)。
 * `recorded=false`は、backendがまだ記録していないクライアントの予測(自動信頼ルールの評価結果。`ruleMatch`はこのときだけ入る)。
 */
final class ApplicationClientState
{
    /**
     * @param  array<int, string>  $redirectUris
     * @param  array<int, array{redirect_url: string, label: string}>  $ruleSnapshots
     */
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly array $redirectUris,
        public readonly bool $recorded,
        public readonly bool $trusted,
        public readonly string $trustBasis,
        public readonly array $ruleSnapshots,
        public readonly bool $blocked,
        public readonly string $refreshTokenPolicy,
        public readonly ?bool $isConfidential = null,
        public readonly ?string $trustedChangedByName = null,
        public readonly ?CarbonInterface $trustedChangedAt = null,
        public readonly ?string $blockedChangedByName = null,
        public readonly ?CarbonInterface $blockedChangedAt = null,
        public readonly ?string $ruleMatch = null,
    ) {}

    /** 更新系のスコープを許可できるか(信頼済みで、ブロックされていない)。 */
    public function mayGrantWrite(): bool
    {
        return $this->trusted && ! $this->blocked;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'client_id' => $this->clientId,
            'client_name' => $this->clientName,
            'redirect_uris' => array_values($this->redirectUris),
            'recorded' => $this->recorded,
            'trusted' => $this->trusted,
            'trust_basis' => $this->trustBasis,
            'rule_snapshots' => array_values($this->ruleSnapshots),
            'blocked' => $this->blocked,
            'refresh_token_policy' => $this->refreshTokenPolicy,
            'is_confidential' => $this->isConfidential,
            'trusted_changed_by_name' => $this->trustedChangedByName,
            'trusted_changed_at' => $this->trustedChangedAt?->toIso8601String(),
            'blocked_changed_by_name' => $this->blockedChangedByName,
            'blocked_changed_at' => $this->blockedChangedAt?->toIso8601String(),
            'rule_match' => $this->recorded ? null : $this->ruleMatch,
        ];
    }
}
