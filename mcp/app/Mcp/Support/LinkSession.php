<?php

namespace App\Mcp\Support;

use Illuminate\Contracts\Session\Session;

/**
 * 承認ページ(backendのフロントエンド)経由のSSO連携でWebセッションに持つ状態。
 * nonceはcallbackのクエリではなく必ずこのセッションの値を使う(ログインCSRF・リプレイ対策)。
 * consentは「このユーザーがこのクライアントについて承認ページを通った」ことを示す1回限りのフラグで、
 * コード発行(または認可エラー)の直後に破棄され、Webセッションごと捨てられる。
 */
class LinkSession
{
    private const NONCE = 'mcp_link.nonce';

    private const NONCE_EXPIRES_AT = 'mcp_link.nonce_expires_at';

    private const CONSENT = 'mcp_link.consent';

    public const INTENDED = 'url.intended';

    public function __construct(private readonly Session $session) {}

    public function startNonce(): string
    {
        $nonce = bin2hex(random_bytes(20));
        $this->session->put(self::NONCE, $nonce);
        $this->session->put(self::NONCE_EXPIRES_AT, now()->addMinutes((int) config('mcp.link_nonce_ttl_minutes', 10))->getTimestamp());

        return $nonce;
    }

    /** 有効期限内のnonce。無ければnull。 */
    public function nonce(): ?string
    {
        $nonce = $this->session->get(self::NONCE);
        $expiresAt = (int) $this->session->get(self::NONCE_EXPIRES_AT, 0);

        return is_string($nonce) && $expiresAt >= now()->getTimestamp() ? $nonce : null;
    }

    public function intendedUrl(): ?string
    {
        $url = $this->session->get(self::INTENDED);

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function grantConsent(string $clientId, int|string $userId): void
    {
        $this->session->put(self::CONSENT, ['client_id' => $clientId, 'user_id' => (string) $userId]);
    }

    public function hasConsent(): bool
    {
        return is_array($this->session->get(self::CONSENT));
    }

    public function consentFor(string $clientId, int|string $userId): bool
    {
        $consent = $this->session->get(self::CONSENT);

        return is_array($consent)
            && ($consent['client_id'] ?? null) === $clientId
            && ($consent['user_id'] ?? null) === (string) $userId;
    }

    public function clearPending(): void
    {
        $this->session->forget([self::NONCE, self::NONCE_EXPIRES_AT, self::CONSENT]);
    }
}
