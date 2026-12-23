<?php

namespace App\OAuth;

use App\Models\McpAuditLog;

/**
 * 認可(GET /oauth/authorize の生のクエリ文字列)とトークン(POST /oauth/token のフォーム本文・JSON本文)に送られた
 * `resource` を検査する(RFC 8707)。
 *
 * - フォーム・クエリ: 同名キーを全て列挙する(parse_str は同名キーを後勝ちにするため使わない)。`resource[]` 形式・空文字は不一致。
 * - JSON本文(Content-Type: application/json): `resource` が文字列、または文字列の配列。配列・文字列以外・空は不一致。
 *   JSONとして解釈できない本文は呼び出し側で検査しない(従来どおり通す)。
 * - 未送信は検査しない(拒否も記録もしない)。
 * - 挙動は config('mcp.resource_enforcement') に従う。off: 何もしない。log: 拒否せず記録のみ。
 *   enforce: 認可と authorization_code を拒否する(refresh_token は記録のみ)。不正値は log。
 */
final class ResourceIndicatorValidator
{
    public const MODE_OFF = 'off';

    public const MODE_LOG = 'log';

    public const MODE_ENFORCE = 'enforce';

    public const KIND_AUTHORIZE = 'authorize';

    public const KIND_AUTHORIZATION_CODE = 'authorization_code';

    public const KIND_REFRESH_TOKEN = 'refresh_token';

    public const REJECT_DESCRIPTION = 'The resource parameter must be this MCP server\'s resource URI.';

    /**
     * @param  string  $raw  生の `a=b&c=d` 形式(認可はクエリ文字列、トークンはフォーム本文)
     * @param  string  $kind  KIND_* のいずれか
     * @return string|null 拒否するときの error_description。拒否しないときは null
     */
    public function check(string $raw, string $kind, ?string $clientId): ?string
    {
        return $this->decide($this->fromRaw($raw), $kind, $clientId);
    }

    /**
     * JSON本文の resource を検査する(トークンリクエストのみ)。
     *
     * @param  array<string, mixed>  $body  JSONとして解釈できた本文
     * @return string|null 拒否するときの error_description。拒否しないときは null
     */
    public function checkJson(array $body, string $kind, ?string $clientId): ?string
    {
        return $this->decide($this->fromJson($body), $kind, $clientId);
    }

    /**
     * @param  list<array{value: string, ok: bool}>  $entries
     */
    private function decide(array $entries, string $kind, ?string $clientId): ?string
    {
        $mode = $this->mode();
        if ($mode === self::MODE_OFF || $entries === []) {
            return null;
        }

        $matches = true;
        $firstMismatch = null;
        $firstValue = null;
        foreach ($entries as $entry) {
            if (! $entry['ok']) {
                $matches = false;
                $firstMismatch ??= $entry['value'];
            }
            $firstValue ??= $entry['value'];
        }

        McpAuditLog::recordResource($matches ? 'match' : 'mismatch', $clientId, $firstMismatch ?? $firstValue ?? '');

        $enforced = $mode === self::MODE_ENFORCE && $kind !== self::KIND_REFRESH_TOKEN;
        if ($matches || ! $enforced) {
            return null;
        }

        return self::REJECT_DESCRIPTION;
    }

    private function mode(): string
    {
        $mode = config('mcp.resource_enforcement', self::MODE_LOG);

        return in_array($mode, [self::MODE_OFF, self::MODE_LOG, self::MODE_ENFORCE], true) ? $mode : self::MODE_LOG;
    }

    /**
     * @return list<array{value: string, ok: bool}>
     */
    private function fromRaw(string $raw): array
    {
        $entries = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$rawKey, $rawValue] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($rawKey);
            if ($key !== 'resource' && ! str_starts_with($key, 'resource[')) {
                continue;
            }

            $value = urldecode($rawValue);
            $entries[] = ['value' => $value, 'ok' => $key === 'resource' && $this->matchesResource($value)];
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<array{value: string, ok: bool}>
     */
    private function fromJson(array $body): array
    {
        if (! array_key_exists('resource', $body)) {
            return [];
        }

        $value = $body['resource'];
        if (is_string($value)) {
            return [['value' => $value, 'ok' => $this->matchesResource($value)]];
        }

        if (! is_array($value) || $value === []) {
            return [['value' => '', 'ok' => false]];
        }

        $entries = [];
        foreach ($value as $item) {
            $entries[] = is_string($item)
                ? ['value' => $item, 'ok' => $this->matchesResource($item)]
                : ['value' => '', 'ok' => false];
        }

        return $entries;
    }

    private function matchesResource(string $value): bool
    {
        $canonical = ResourceIndicator::normalize(ResourceIndicator::resourceUri());

        return $value !== '' && $canonical !== null && ResourceIndicator::normalize($value) === $canonical;
    }
}
