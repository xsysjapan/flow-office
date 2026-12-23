<?php

namespace Tests\Support\McpContract;

use InvalidArgumentException;
use PHPUnit\Framework\Assert;

/**
 * MCP(mcp/)が依存するbackendの実応答の契約フィクスチャ(`backend/tests/Contracts/mcp/<name>.json`)を
 * 記録・照合する。フィクスチャは実リクエストと実応答を正規化したスナップショットで、mcp側のテストは
 * これを読んで偽のbackend応答を作る(手書きの応答を使わない)。
 *
 * 正規化: UUID文字列は出現順に`{uuid:1}`,`{uuid:2}`…へ置き換える(パス内のUUIDも対象)。
 * ISO8601日時文字列(`T`区切り)は`{datetime}`へ置き換える。文字列先頭のURLのorigin(スキーム+ホスト+ポート。
 * ページネーションのlinks等)は`{base_url}`へ置き換える(APP_URLの違いで変わらないようにするため)。
 * 連想配列のキーは辞書順にソートする。
 * 整形JSON(インデント4・末尾改行)で書く。空のquery・bodyは`{}`で書く。
 *
 * 照合は完全一致(不一致・ファイル無しは失敗)。`UPDATE_CONTRACTS=1`のときだけファイルを書き換える。
 * フィクスチャの値を手で編集しない(必ずテストで生成し、差分をレビューしてコミットする)。
 */
final class ContractRecorder
{
    private const UUID_PATTERN = '/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/';

    private const DATETIME_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/';

    private const NAME_PATTERN = '/^[a-z0-9_]+$/';

    /** 文字列の先頭にある origin(スキーム+ホスト+ポート)。パスやクエリは残す。 */
    private const ORIGIN_PATTERN = '#^https?://[^/?\#]+#';

    private const BASE_URL_PLACEHOLDER = '{base_url}';

    public function __construct(
        private readonly string $directory,
        private readonly bool $update,
    ) {}

    /** 既定のフィクスチャ置き場所と、環境変数`UPDATE_CONTRACTS=1`による更新モードで作る。 */
    public static function fromEnvironment(): self
    {
        return new self(base_path('tests/Contracts/mcp'), getenv('UPDATE_CONTRACTS') === '1');
    }

    /**
     * @param  array{method: string, path: string, query?: array<string, mixed>, body?: array<string, mixed>}  $request
     * @param  array{status: int, body: mixed}  $response
     */
    public function assertContract(string $name, array $request, array $response): void
    {
        $this->writeOrAssert($name, $this->render($name, $request, $response));
    }

    /**
     * リクエストを伴わないフィクスチャ(ルート定義の一覧など、実行時に機械的に作る値)を記録・照合する。
     * 照合・更新の規則は assertContract と同じ。
     *
     * @param  array<mixed>  $document
     */
    public function assertFixture(string $name, array $document): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("契約フィクスチャ名が不正: {$name}");
        }

        $this->writeOrAssert($name, json_encode(
            self::sortKeys($document),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )."\n");
    }

    private function writeOrAssert(string $name, string $actual): void
    {
        $file = $this->path($name);

        if ($this->update) {
            if (! is_dir($this->directory)) {
                mkdir($this->directory, 0777, true);
            }
            file_put_contents($file, $actual);

            return;
        }

        Assert::assertFileExists(
            $file,
            "契約フィクスチャ {$name} が無い。UPDATE_CONTRACTS=1 で生成し、差分を確認してコミットする。",
        );
        Assert::assertSame(
            file_get_contents($file),
            $actual,
            "契約フィクスチャ {$name} と実応答が一致しない。backendの応答が変わった可能性がある。"
            .'意図した変更なら UPDATE_CONTRACTS=1 で再生成し、差分をレビューする。',
        );
    }

    /**
     * @param  array{method: string, path: string, query?: array<string, mixed>, body?: array<string, mixed>}  $request
     * @param  array{status: int, body: mixed}  $response
     */
    public function render(string $name, array $request, array $response): string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("契約フィクスチャ名が不正: {$name}");
        }

        // ドキュメント全体(name → request → response)を1つとして正規化し、UUID番号はドキュメント全体で共有する。
        // キーはソート後に走査されるため request が response より先に番号を得る(mcp側はrequestだけを1から正規化する)。
        $document = self::normalize([
            'name' => $name,
            'request' => [
                'method' => strtoupper($request['method']),
                'path' => $request['path'],
                'query' => $request['query'] ?? [],
                'body' => $request['body'] ?? [],
            ],
            'response' => [
                'status' => $response['status'],
                'body' => $response['body'],
            ],
        ]);

        // 空配列は JSON の [] になるため、空のquery・bodyはオブジェクト {} として書く。
        $document['request']['query'] = self::emptyToObject($document['request']['query']);
        $document['request']['body'] = self::emptyToObject($document['request']['body']);

        return json_encode(
            $document,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )."\n";
    }

    public function path(string $name): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$name.'.json';
    }

    /**
     * 連想配列のキーを全階層で辞書順にソートしてから、ドキュメント全体の走査順にUUID・日時を置き換える
     * (リストの順序は変えない)。UUIDの番号はキーソート後の出現順で振る。
     *
     * @return array<mixed>
     */
    public static function normalize(mixed $value): mixed
    {
        $uuids = [];

        return self::normalizeValue(self::sortKeys($value), $uuids);
    }

    /** キーを全階層で辞書順にソートする(リストの順序は変えない)。UUIDの置換は行わない。 */
    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = self::sortKeys($item);
        }
        if (! array_is_list($result)) {
            ksort($result, SORT_STRING);
        }

        return $result;
    }

    /**
     * @param  array<string, int>  $uuids  UUID(小文字)→出現順の番号
     */
    private static function normalizeValue(mixed $value, array &$uuids): mixed
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = self::normalizeValue($item, $uuids);
            }

            return $result;
        }

        if (is_string($value)) {
            if (preg_match(self::DATETIME_PATTERN, $value) === 1) {
                return '{datetime}';
            }

            // ページネーションのURL等に出る origin(スキーム+ホスト+ポート)は APP_URL で変わるため、
            // 環境に依存しないプレースホルダへ置き換える(ローカル http://localhost と CI http://localhost:8000 を同じに扱う)。
            $value = preg_replace(self::ORIGIN_PATTERN, self::BASE_URL_PLACEHOLDER, $value);

            return preg_replace_callback(self::UUID_PATTERN, function (array $match) use (&$uuids): string {
                $key = strtolower($match[0]);
                $uuids[$key] ??= count($uuids) + 1;

                return '{uuid:'.$uuids[$key].'}';
            }, $value);
        }

        return $value;
    }

    private static function emptyToObject(mixed $value): mixed
    {
        return $value === [] ? new \stdClass : $value;
    }
}
