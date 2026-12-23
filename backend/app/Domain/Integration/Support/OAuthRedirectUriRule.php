<?php

namespace App\Domain\Integration\Support;

/**
 * OAuth2クライアントのredirect URIの検証規則(docs/changesets/20261224-admin-oauth-client-management 決定4・R6)。
 * mcp側(`ClientRegistrar`)と同じ規則。規則は docs/25 に1か所で記載する。
 *
 * - `https`のURL。`http`はホストが完全一致で`localhost`・`127.0.0.1`・`[::1]`のときだけ許可。
 * - userinfo(`user@`)・フラグメント・ワイルドカード(`*`)・`\`・パスの`..`・カスタムスキームは不可。
 * - 1件は2048文字以内。件数(1〜10件)と重複(正規化後)は呼び出し側で検査する(`normalize`で比べる)。
 */
final class OAuthRedirectUriRule
{
    public const MAX_COUNT = 10;

    public const MAX_LENGTH = 2048;

    /** @var array<int, string> ローカル開発で`http`を許すホスト(完全一致・小文字)。 */
    private const LOCAL_HTTP_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * 1件の規則違反を返す(問題なければnull)。
     */
    public static function problem(mixed $uri): ?string
    {
        if (! is_string($uri) || $uri === '') {
            return 'redirect URIは文字列で指定してください。';
        }

        if (mb_strlen($uri) > self::MAX_LENGTH) {
            return 'redirect URIは2048文字以内で指定してください。';
        }

        if (str_contains($uri, '*') || str_contains($uri, '\\') || preg_match('/\s/u', $uri) === 1) {
            return 'redirect URIに * ・ \\ ・空白は使えません。';
        }

        $parts = parse_url($uri);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return 'redirect URIは https:// で始まるURLで指定してください。';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'redirect URIにユーザー情報(user@)は含められません。';
        }

        if (isset($parts['fragment'])) {
            return 'redirect URIにフラグメント(#)は含められません。';
        }

        if (str_contains($parts['path'] ?? '', '..')) {
            return 'redirect URIのパスに .. は使えません。';
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if ($scheme === 'https') {
            return null;
        }

        if ($scheme === 'http' && in_array($host, self::LOCAL_HTTP_HOSTS, true)) {
            return null;
        }

        return 'redirect URIは https のURLにしてください(http は localhost・127.0.0.1・[::1] のみ)。';
    }

    /**
     * 重複の判定に使う正規化(スキーム・ホストを小文字にする。パスとポートはそのまま)。
     */
    public static function normalize(string $uri): string
    {
        $parts = parse_url($uri);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return $uri;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).$port.($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
