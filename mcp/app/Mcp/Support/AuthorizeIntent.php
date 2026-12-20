<?php

namespace App\Mcp\Support;

use App\Models\McpClient;
use Laravel\Passport\Passport;

/**
 * セッションの url.intended(未ログインで /oauth/authorize に来たときの元のURL)から、
 * client_id と redirect_uri を取り出して再検証する。コールバックのクエリに付いた値は一切信用しない。
 * 検証: パスが /oauth/authorize、クライアントが存在し失効しておらず、redirect_uri がクライアントの
 * 登録済みredirect URIのいずれかと完全一致(省略時はクライアントに登録された1件目)。
 */
final class AuthorizeIntent
{
    private function __construct(
        public readonly McpClient $client,
        public readonly string $redirectUri,
        public readonly string $url,
    ) {}

    public static function from(?string $url): ?self
    {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || ! str_ends_with((string) ($parts['path'] ?? ''), '/oauth/authorize')) {
            return null;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        $clientId = $query['client_id'] ?? null;
        if (! is_string($clientId) || $clientId === '') {
            return null;
        }

        $client = Passport::client()->newQuery()->find($clientId);
        if (! $client instanceof McpClient || $client->revoked) {
            return null;
        }

        $registered = $client->redirect_uris;
        $redirectUri = $query['redirect_uri'] ?? ($registered[0] ?? null);
        if (! is_string($redirectUri) || ! in_array($redirectUri, $registered, true)) {
            return null;
        }

        return new self($client, $redirectUri, $url);
    }

    public function redirectHost(): string
    {
        return (string) (parse_url($this->redirectUri, PHP_URL_HOST) ?: '');
    }
}
