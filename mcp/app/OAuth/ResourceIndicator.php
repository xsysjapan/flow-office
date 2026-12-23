<?php

namespace App\OAuth;

/**
 * RFC 8707 の resource。このMCPサーバーの正規リソースURIと、受信した値の正規化の規則を1か所に置く。
 * PRM(ProtectedResourceMetadataController)の resource と、認可・トークンの検査(ResourceIndicatorValidator)が共有する。
 */
final class ResourceIndicator
{
    /** 正規リソースURI(末尾スラッシュなし)。MCPのマウントURL。 */
    public static function resourceUri(): string
    {
        return url('/'.trim((string) config('mcp.path', '/'), '/'));
    }

    /**
     * 比較用の正規形。scheme・hostを小文字化し、既定ポート(https:443・http:80)を除き、パーセントエンコードの
     * 16進を大文字にし、パスの末尾スラッシュを除く。クエリ・フラグメント・ユーザー情報・制御文字・空白を含む値、
     * scheme/hostの無い値は null(一致しない)。
     */
    public static function normalize(string $uri): ?string
    {
        if ($uri === '' || preg_match('/[\x00-\x20\x7F]/', $uri) === 1 || str_contains($uri, '?') || str_contains($uri, '#')) {
            return null;
        }

        $parts = parse_url($uri);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $defaultPort = match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => null,
        };
        $portPart = ($port === null || $port === $defaultPort) ? '' : ':'.$port;

        $path = preg_replace_callback(
            '/%[0-9a-fA-F]{2}/',
            fn (array $m): string => strtoupper($m[0]),
            rtrim($parts['path'] ?? '', '/'),
        ) ?? '';

        return $scheme.'://'.strtolower($parts['host']).$portPart.$path;
    }
}
