<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * backend/tests/Contracts/mcp/<name>.json(backend側が記録したMCP経路の実リクエスト・実応答の契約フィクスチャ)を
 * 読み、mcpのテストの応答と照合に使う。フィクスチャ形式:
 *   {"name":"<name>","request":{"method":"POST","path":"/attendance/months/2026-11/submit","query":{},"body":{...}},
 *    "response":{"status":200,"body":{...}}}
 *
 * 正規化の規則(backend側のContractRecorderと同じ規則にそろえる。両方で変更するときは揃えて変えること):
 * 1. 対象は、キーをアルファベット順に並べ替えた後の、正規化後の出現順。UUID文字列(文字列中の部分一致も含む。パス中のUUID)は
 *    {uuid:1}, {uuid:2}... へ置き換える。同じUUID(大文字小文字を区別しない)は同じ番号。
 * 2. ISO8601の日時文字列(例 2026-11-30T09:00:00.000000Z)は {datetime} へ置き換える(文字列全体が一致した場合のみ)。
 * 3. それ以外の値(数値・真偽・null・その他の文字列)は変えない。JSONのオブジェクトは連想配列、空の{}は[]として比較する。
 *
 * 照合(assertRequestMatches)は、実際に送られたリクエストを上の規則で正規化し、フィクスチャの request と完全一致させる。
 * テストでは更新しない(フィクスチャの生成・更新は backend/ 側の UPDATE_CONTRACTS=1 のみ)。
 */
final class ContractFixtures
{
    /** テストで別のディレクトリを使うとき(null のときは backend/tests/Contracts/mcp)。 */
    public static ?string $directory = null;

    private const UUID_PATTERN = '/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/';

    private const DATETIME_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/';

    /** {datetime} を応答へ展開するときの固定値。 */
    public const DATETIME_PLACEHOLDER_VALUE = '2026-11-20T09:00:00.000000Z';

    public static function directory(): string
    {
        // mcp/tests/Support から見た相対パス(backendはmcpと同じリポジトリの兄弟ディレクトリ)。
        return self::$directory ?? dirname(__DIR__, 2).'/../backend/tests/Contracts/mcp';
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RuntimeException フィクスチャが無い・読めない場合
     */
    public static function load(string $name): array
    {
        $path = self::directory().'/'.$name.'.json';
        if (! is_file($path)) {
            throw new RuntimeException("契約フィクスチャが見つかりません: {$path}");
        }

        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException("契約フィクスチャの形式が不正です: {$path}");
        }

        return $decoded;
    }

    /**
     * 上の正規化規則で値を正規化する。$uuidMap を渡すと、複数の値で同じUUIDの番号を共有する。
     *
     * @param  array<string, int>|null  $uuidMap
     */
    public static function normalize(mixed $value, ?array &$uuidMap = null): mixed
    {
        $uuidMap ??= [];

        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = self::normalize($item, $uuidMap);
            }

            return $normalized;
        }

        if (is_string($value)) {
            if (preg_match(self::DATETIME_PATTERN, $value) === 1) {
                return '{datetime}';
            }

            return preg_replace_callback(self::UUID_PATTERN, function (array $match) use (&$uuidMap): string {
                $key = strtolower($match[0]);
                $uuidMap[$key] ??= count($uuidMap) + 1;

                return '{uuid:'.$uuidMap[$key].'}';
            }, $value);
        }

        return $value;
    }

    /**
     * フィクスチャの response を、テストのフェイクbackendが返す実値に展開する(正規化の逆)。
     * {uuid:N} は $uuids[N] の値(未指定のNは決定的なダミーUUID)、{datetime} は固定の日時にする。
     *
     * @param  array<int, string>  $uuids
     * @return array{status: int, body: mixed}
     */
    public static function response(string $name, array $uuids = []): array
    {
        $response = self::load($name)['response'] ?? null;
        if (! is_array($response) || ! isset($response['status'])) {
            throw new RuntimeException("契約フィクスチャ {$name} に response.status がありません。");
        }

        return ['status' => (int) $response['status'], 'body' => self::materialize($response['body'] ?? [], $uuids)];
    }

    /** @param  array<int, string>  $uuids */
    private static function materialize(mixed $value, array $uuids): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item) => self::materialize($item, $uuids), $value);
        }

        if (is_string($value)) {
            if ($value === '{datetime}') {
                return self::DATETIME_PLACEHOLDER_VALUE;
            }

            return preg_replace_callback('/\{uuid:(\d+)\}/', function (array $match) use ($uuids): string {
                $number = (int) $match[1];

                return $uuids[$number] ?? sprintf('00000000-0000-7000-8000-%012d', $number);
            }, $value);
        }

        return $value;
    }

    /**
     * 実際に送られたリクエストが、フィクスチャの request と完全一致することを確認する
     * (メソッド・パス・クエリ・ボディ。パスはbackend APIのベースURLからの相対パス)。
     */
    public static function assertRequestMatches(Request $sent, string $name): void
    {
        $expected = self::load($name)['request'] ?? null;
        if (! is_array($expected)) {
            throw new RuntimeException("契約フィクスチャ {$name} に request がありません。");
        }

        Assert::assertSame(
            self::normalize($expected),
            self::normalize(self::requestShape($sent)),
            "送信したリクエストが契約フィクスチャ {$name} と一致しません。",
        );
    }

    /** @return array{method: string, path: string, query: array<string, mixed>, body: array<string, mixed>} */
    private static function requestShape(Request $sent): array
    {
        $method = strtoupper($sent->method());
        $url = $sent->url();

        $basePath = rtrim((string) parse_url((string) config('mcp.backend_api_base_url'), PHP_URL_PATH), '/');
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($path, $basePath.'/')) {
            $path = substr($path, strlen($basePath));
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $body = $method === 'GET' ? [] : (array) $sent->data();

        return ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body];
    }
}
