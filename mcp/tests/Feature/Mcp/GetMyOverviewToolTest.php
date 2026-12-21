<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesContractBackend;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * get_my_overview(自分の情報の総合)が呼ぶbackendの GET /me/overview の呼び方と応答の扱い。
 * 応答は backend の契約フィクスチャ(my_overview__*)から作り、送ったリクエストはフィクスチャと完全一致させる。
 * 必要スコープは profile:self:read のみで、許可の無いブロックは backend が省くため、縮小した連携でも失効しない。
 */
class GetMyOverviewToolTest extends TestCase
{
    use FakesContractBackend, RefreshDatabase;

    /** 全ブロックが返る限定トークン(profile・attendance・leave・notifications・tasks)の契約。 */
    private const CONTRACT_ALL = 'my_overview__limited_token';

    /** profile:self:read のみの限定トークンの契約(一部のブロックは blocks_unavailable)。 */
    private const CONTRACT_PROFILE_ONLY = 'my_overview__profile_only_token';

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    /** 遅延ロードのツールは execute_tools 経由で呼ぶ。 */
    private function executeOne(string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => $name, 'arguments' => (object) $arguments]]]]);
        $response->assertOk();

        return json_decode($this->rpcBody($response)['result']['content'][0]['text'], true)['results'][0];
    }

    /** 最後に送ったGET /me/overview のクエリ(include)を返す。無ければ null。 */
    private function sentIncludeQuery(): ?string
    {
        $request = $this->lastSentRequest('GET', '/me/overview');
        $this->assertNotNull($request, 'GET /me/overview が送られていない');
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query['include'] ?? null;
    }

    public function test_all_blocks_call_the_contract_request_and_return_the_backend_data_as_is(): void
    {
        $this->fakeAccess();
        $this->fakeBackendFromContract(self::CONTRACT_ALL);
        $this->actingAsLinkedUser(['attendance:self:read', 'leave:self:read', 'notifications:self:read', 'tasks:self:read']);

        $result = $this->executeOne('get_my_overview', []);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertSentMatchesContract(self::CONTRACT_ALL);

        // mcp側で加工せず、backendの応答(data で包んだ形)をそのまま返す。
        $payload = json_decode($result['content'][0]['text'], true);
        $this->assertSame(ContractFixtures::response(self::CONTRACT_ALL)['body'], $payload);
        $this->assertSame([], $payload['data']['blocks_unavailable']);
        $this->assertSame(0, $payload['data']['notifications']['unread_count']);
    }

    public function test_profile_only_token_returns_the_allowed_block_and_does_not_fail_the_link(): void
    {
        $this->fakeAccess();
        $this->fakeBackendFromContract(self::CONTRACT_PROFILE_ONLY);
        $this->actingAsLinkedUser([]);

        $first = $this->executeOne('get_my_overview', []);
        $this->assertFalse($first['isError'] ?? false, json_encode($first));
        $this->assertSentMatchesContract(self::CONTRACT_PROFILE_ONLY);

        $payload = json_decode($first['content'][0]['text'], true);
        $this->assertSame(ContractFixtures::response(self::CONTRACT_PROFILE_ONLY)['body'], $payload);
        $this->assertSame(['today', 'month', 'leave', 'notifications', 'tasks'], $payload['data']['blocks_unavailable']);

        // 403で連携が失効していない(2回目も同じ連携で呼べる)。
        $second = $this->executeOne('get_my_overview', []);
        $this->assertFalse($second['isError'] ?? false, json_encode($second));
    }

    public function test_include_array_is_sent_as_a_comma_separated_string(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/me/overview*' => Http::response(['data' => ['blocks_unavailable' => []]], 200)]);
        $this->actingAsLinkedUser(['attendance:self:read']);

        $result = $this->executeOne('get_my_overview', ['include' => ['today', 'month']]);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertSame('today,month', $this->sentIncludeQuery());
    }

    public function test_include_string_is_normalized_to_the_same_comma_separated_form(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/me/overview*' => Http::response(['data' => ['blocks_unavailable' => []]], 200)]);
        $this->actingAsLinkedUser(['attendance:self:read']);

        $result = $this->executeOne('get_my_overview', ['include' => ' today , month ,']);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertSame('today,month', $this->sentIncludeQuery());
    }

    public function test_omitted_or_empty_include_requests_all_blocks_without_the_query(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/me/overview*' => Http::response(['data' => ['blocks_unavailable' => []]], 200)]);
        $this->actingAsLinkedUser(['attendance:self:read']);

        $this->executeOne('get_my_overview', []);
        $this->assertNull($this->sentIncludeQuery());

        $this->executeOne('get_my_overview', ['include' => []]);
        $this->assertNull($this->sentIncludeQuery());
    }

    public function test_unknown_include_value_is_a_validation_error_and_backend_is_not_called(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/me/overview*' => Http::response(['data' => []], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $array = $this->executeOne('get_my_overview', ['include' => ['today', 'bogus']]);
        $this->assertTrue($array['isError'] ?? false, json_encode($array));

        $string = $this->executeOne('get_my_overview', ['include' => 'today,bogus']);
        $this->assertTrue($string['isError'] ?? false, json_encode($string));

        $this->assertFalse($this->wasSent('GET', '/me/overview'));
    }
}
