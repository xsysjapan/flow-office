<?php

namespace App\Mcp\Support;

use RuntimeException;
use Throwable;

/**
 * backend/ への接続失敗・タイムアウト(Http の ConnectionException のラップ)。
 * backendが応答を返していないため、操作が実行されたかどうかは分からない。連携は失効させない。
 *
 * - probe=true: 確認用の呼び出し(/access/me・リフレッシュ時の確認)。操作は行っていない。
 * - probe=false: ツール本体の呼び出し。POST/PUT/DELETEは実行済みの可能性がある。GETは変更していない。
 */
class BackendUnreachableException extends RuntimeException
{
    public function __construct(
        public readonly string $method,
        public readonly bool $probe,
        ?Throwable $previous = null,
    ) {
        parent::__construct(self::messageFor($method, $probe), 0, $previous);
    }

    /**
     * ツールの応答文言(結果は backend_error)。
     */
    public static function messageFor(string $method, bool $probe): string
    {
        if ($probe) {
            return 'flow-officeの応答がありません。操作は実行していません。時間をおいて再試行してください。';
        }

        if (in_array(strtoupper($method), ['POST', 'PUT', 'DELETE'], true)) {
            return 'flow-officeの応答がタイムアウトしました。操作は実行済みの可能性があります。再実行する前に現在の状態を確認してください。';
        }

        return 'flow-officeの応答がタイムアウトしました。操作は変更していません。再試行できます。';
    }
}
