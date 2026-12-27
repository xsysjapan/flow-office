<?php

namespace App\Domain\Integration\Services;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * mcp/が発行した署名付き`request`(JWT)の検証。alg=HS256固定(none等は拒否)、exp・issを検証し、
 * claimsの形を確かめる。鍵は`config('mcp_link.request_key')`(docs/changesets/20261220-ai-connector-mcp/spec.md
 * インターフェース契約)。
 */
class McpLinkRequestVerifier
{
    /**
     * @return array{client_id: string, client_name: string, verified: bool, redirect_host: string, redirect_uris: array<int, string>, scopes: array<int, string>, nonce: string, callback: string, exp: int}
     *
     * @throws DomainRuleException
     */
    public function verify(string $jwt): array
    {
        $key = (string) config('mcp_link.request_key');
        if ($key === '') {
            throw new DomainRuleException('MCP連携が設定されていません。');
        }

        try {
            // Keyにalgを固定するため、ヘッダーのalgがHS256以外(none等)のJWTはライブラリが拒否する。
            $claims = (array) JWT::decode($jwt, new Key($key, 'HS256'));
        } catch (Throwable) {
            throw new DomainRuleException('許可の要求が不正または期限切れです。');
        }

        if (($claims['iss'] ?? null) !== config('mcp_link.issuer')) {
            throw new DomainRuleException('許可の要求が不正です。');
        }

        foreach (['client_id', 'client_name', 'redirect_host', 'callback'] as $field) {
            if (! isset($claims[$field]) || ! is_string($claims[$field]) || $claims[$field] === '') {
                throw new DomainRuleException('許可の要求が不正です。');
            }
        }
        if (! isset($claims['verified']) || ! is_bool($claims['verified'])) {
            throw new DomainRuleException('許可の要求が不正です。');
        }
        if (! isset($claims['nonce']) || ! is_string($claims['nonce']) || strlen($claims['nonce']) < 32) {
            throw new DomainRuleException('許可の要求が不正です。');
        }
        $scopes = $claims['scopes'] ?? null;
        if (! is_array($scopes) || $scopes === [] || array_filter($scopes, fn ($scope) => ! is_string($scope)) !== []) {
            throw new DomainRuleException('許可の要求が不正です。');
        }
        if (! isset($claims['exp']) || ! is_int($claims['exp'])) {
            throw new DomainRuleException('許可の要求が不正です。');
        }
        // クライアントの登録済みのリダイレクトURI(接続先)。項目が無ければ空配列(接続先の判定に使えない)。
        $redirectUris = $claims['redirect_uris'] ?? [];
        if (! is_array($redirectUris) || array_filter($redirectUris, fn ($uri) => ! is_string($uri)) !== []) {
            throw new DomainRuleException('許可の要求が不正です。');
        }

        return [
            'client_id' => $claims['client_id'],
            'client_name' => $claims['client_name'],
            'verified' => $claims['verified'],
            'redirect_host' => $claims['redirect_host'],
            'redirect_uris' => array_values($redirectUris),
            'scopes' => array_values($scopes),
            'nonce' => $claims['nonce'],
            'callback' => $claims['callback'],
            'exp' => $claims['exp'],
        ];
    }

    /**
     * `callback`が許可リストの完全一致か。
     */
    public function isCallbackAllowed(string $callback): bool
    {
        return in_array($callback, (array) config('mcp_link.callback_allowed', []), true);
    }

    /**
     * `callback`に`query`(例: `code=xxx`)を結合する(既存のクエリがあれば`&`)。
     */
    public static function appendQuery(string $callback, string $query): string
    {
        return $callback.(str_contains($callback, '?') ? '&' : '?').$query;
    }
}
