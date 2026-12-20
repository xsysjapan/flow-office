<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Assert;
use Tests\Support\ContractFixtures;

/**
 * backend/ の契約フィクスチャ(backend/tests/Contracts/mcp。backendが実際に返した応答と受けたリクエストの記録)を
 * フェイクbackendの応答として使い、mcpが送ったリクエストをフィクスチャの request と完全一致で照合する。
 * 応答を手書きしないための唯一の入口(台本テスト・MCPの契約テストで使う)。
 */
trait FakesContractBackend
{
    use FakesBackend;

    /**
     * フィクスチャの応答を、そのパスへのbackendの応答として返す(同じパスは後から登録したものが上書きする)。
     *
     * @param  array<int, string>  $uuids  {uuid:N} に入れる実UUID(指定しないNは決定的なダミー)
     */
    protected function fakeBackendFromContract(string $name, array $uuids = []): void
    {
        $this->fakeBackendFromContractSequence([$name], $uuids);
    }

    /**
     * 同じメソッド・パスの契約を順番に返す(1回目は names[0]、2回目は names[1]…。最後の1つは以降もそれを返す)。
     * 例: 1回目が422、選び直した2回目が200、という台本に使う。
     *
     * @param  list<string>  $names
     * @param  array<int, string>  $uuids
     */
    protected function fakeBackendFromContractSequence(array $names, array $uuids = []): void
    {
        $requests = [];
        $responses = [];
        foreach ($names as $name) {
            $requests[] = ContractFixtures::load($name)['request'];
            $responses[] = ContractFixtures::response($name, $uuids);
        }

        $path = $requests[0]['path'];
        foreach ($requests as $request) {
            if ($request['path'] !== $path) {
                throw new LogicException('同じ応答列に異なるパスの契約を混ぜている: '.implode(', ', $names));
            }
        }

        $queue = $responses;
        $this->fakeBackend([
            '*'.$path.'*' => function (Request $request) use (&$queue) {
                $response = count($queue) > 1 ? array_shift($queue) : $queue[0];

                return Http::response($response['body'], $response['status']);
            },
        ]);
    }

    /**
     * 送信済みのリクエストのうち、契約と同じメソッド・パスのものを、フィクスチャの request と完全一致で照合する。
     * 同じ契約のリクエストが複数あるときは $occurrence で選ぶ(0始まり。負の値は後ろから数える。既定は最後)。
     */
    protected function assertSentMatchesContract(string $name, int $occurrence = -1): void
    {
        $expected = ContractFixtures::load($name)['request'];

        $sent = Http::recorded()
            ->filter(fn ($pair) => strtoupper($expected['method']) === $pair[0]->method()
                && str_ends_with((string) parse_url($pair[0]->url(), PHP_URL_PATH), $expected['path']))
            ->values();

        Assert::assertNotCount(0, $sent, "契約 {$name}({$expected['method']} {$expected['path']})に対応するリクエストが送信されていない");

        $index = $occurrence < 0 ? $sent->count() + $occurrence : $occurrence;
        Assert::assertArrayHasKey($index, $sent->all(), "契約 {$name} の送信 #{$occurrence} が無い");

        ContractFixtures::assertRequestMatches($sent[$index][0], $name);
    }

    /** 送信済みの最後のリクエストのうち、メソッド・パス(部分一致)に合うもの。 */
    protected function lastSentRequest(string $method, string $pathSuffix): ?Request
    {
        $matches = Http::recorded()
            ->filter(fn ($pair) => strtoupper($method) === $pair[0]->method()
                && str_ends_with((string) parse_url($pair[0]->url(), PHP_URL_PATH), $pathSuffix));

        return $matches->isEmpty() ? null : $matches->last()[0];
    }

    /** 送信されたかどうか(パス末尾で判定)。 */
    protected function wasSent(string $method, string $pathSuffix): bool
    {
        return $this->lastSentRequest($method, $pathSuffix) !== null;
    }
}
