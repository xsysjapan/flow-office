<?php

namespace Tests\Unit\McpContract;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Tests\Support\McpContract\ContractRecorder;

class ContractRecorderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/contract-recorder-'.uniqid('', true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*.json') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    /** @return array{method: string, path: string, query: array<string, mixed>, body: array<string, mixed>} */
    private function request(): array
    {
        return [
            'method' => 'get',
            'path' => '/users/11111111-2222-3333-4444-555555555555/details',
            'query' => ['q' => '太郎', 'per_page' => 20],
            'body' => [],
        ];
    }

    /** @return array{status: int, body: mixed} */
    private function response(): array
    {
        return [
            'status' => 200,
            'body' => [
                'data' => [
                    ['name' => '山田 太郎', 'id' => 'bbbbbbbb-0000-0000-0000-000000000002', 'created_at' => '2026-12-20T09:00:00.000000Z'],
                    ['id' => 'aaaaaaaa-0000-0000-0000-000000000001', 'date' => '2026-12-20', 'note' => 'a/b'],
                ],
            ],
        ];
    }

    public function test_uuids_are_numbered_in_order_of_appearance_after_key_sort_including_inside_paths(): void
    {
        $document = ContractRecorder::normalize([
            'path' => '/users/11111111-2222-3333-4444-555555555555',
            'ids' => ['aaaaaaaa-0000-0000-0000-000000000001', 'AAAAAAAA-0000-0000-0000-000000000001', 'bbbbbbbb-0000-0000-0000-000000000002'],
        ]);

        // キーは ids → path の順にソートされるため、ids の UUID が先に番号を得る。
        $this->assertSame(['{uuid:1}', '{uuid:1}', '{uuid:2}'], $document['ids']);
        $this->assertSame('/users/{uuid:3}', $document['path']);
    }

    public function test_uuids_in_request_are_numbered_after_key_sort_regardless_of_insertion_order_and_shared_with_response(): void
    {
        $recorder = new ContractRecorder($this->directory, update: false);
        // キーの挿入順は path → query → body(z → a)。ソート後は body(a → z) → path → query の順に番号が振られる。
        $request = [
            'method' => 'post',
            'path' => '/users/cccccccc-0000-0000-0000-000000000003/notes',
            'query' => ['owner' => 'bbbbbbbb-0000-0000-0000-000000000002'],
            'body' => ['z' => 'aaaaaaaa-0000-0000-0000-000000000001', 'a' => 'dddddddd-0000-0000-0000-000000000004'],
        ];
        $response = [
            'status' => 200,
            'body' => ['id' => 'eeeeeeee-0000-0000-0000-000000000005', 'ref' => 'aaaaaaaa-0000-0000-0000-000000000001'],
        ];

        $text = $recorder->render('sample__order', $request, $response);
        $document = json_decode($text, true);

        $this->assertSame(['a' => '{uuid:1}', 'z' => '{uuid:2}'], $document['request']['body']);
        $this->assertSame('/users/{uuid:3}/notes', $document['request']['path']);
        $this->assertSame(['owner' => '{uuid:4}'], $document['request']['query']);
        // 応答は続きの番号(既出のUUIDは同じ番号)。
        $this->assertSame(['id' => '{uuid:5}', 'ref' => '{uuid:2}'], $document['response']['body']);

        // mcp側はリクエストだけを1から正規化する。それがフィクスチャのrequest部と一致する。
        $this->assertSame(
            ContractRecorder::normalize(['method' => 'POST'] + $request),
            $document['request'],
        );

        // キーの挿入順を変えても同じ出力になる。
        $reordered = [
            'body' => $request['body'],
            'query' => $request['query'],
            'path' => $request['path'],
            'method' => 'POST',
        ];
        $this->assertSame($text, $recorder->render('sample__order', $reordered, $response));
    }

    public function test_iso8601_datetimes_become_a_placeholder_and_other_strings_are_kept(): void
    {
        $document = ContractRecorder::normalize([
            'a' => '2026-12-20T09:00:00.000000Z',
            'b' => '2026-12-20T09:00:00+09:00',
            'c' => '2026-12-20',
            'd' => '2026-12-20 09:00:00',
            'e' => 'ただの文字列',
        ]);

        $this->assertSame('{datetime}', $document['a']);
        $this->assertSame('{datetime}', $document['b']);
        $this->assertSame('2026-12-20', $document['c']);
        $this->assertSame('2026-12-20 09:00:00', $document['d']);
        $this->assertSame('ただの文字列', $document['e']);
    }

    public function test_url_origins_are_replaced_so_that_host_and_port_do_not_change_the_fixture(): void
    {
        $recorder = new ContractRecorder($this->directory, update: false);
        $request = $this->request();
        $response = fn (string $origin): array => [
            'status' => 200,
            'body' => [
                'links' => ['first' => $origin.'/api/users/search?page=1', 'next' => null],
                'meta' => ['path' => $origin.'/api/users/search', 'links' => [['url' => $origin.'/api/users/search?page=1']]]],
        ];

        // ローカル(APP_URL=http://localhost)とCI(APP_URL=http://localhost:8000)で同じ正規化結果になる。
        $local = $recorder->render('sample__origin', $request, $response('http://localhost'));
        $ci = $recorder->render('sample__origin', $request, $response('http://localhost:8000'));
        $https = $recorder->render('sample__origin', $request, $response('https://example.test:8443'));

        $this->assertSame($local, $ci);
        $this->assertSame($local, $https);

        $document = json_decode($local, true);
        $this->assertSame('{base_url}/api/users/search?page=1', $document['response']['body']['links']['first']);
        $this->assertSame('{base_url}/api/users/search', $document['response']['body']['meta']['path']);
        $this->assertStringNotContainsString('localhost', $local);
        $this->assertStringNotContainsString('8000', $local);
    }

    public function test_url_origin_is_only_replaced_at_the_start_of_a_string(): void
    {
        $document = ContractRecorder::normalize([
            'a' => 'http://localhost/api/x',
            'b' => '参照: http://localhost/api/x',
        ]);

        $this->assertSame('{base_url}/api/x', $document['a']);
        $this->assertSame('参照: http://localhost/api/x', $document['b']);
    }

    public function test_associative_keys_are_sorted_recursively_but_list_order_is_kept(): void
    {
        $document = ContractRecorder::normalize([
            'zeta' => ['b' => 1, 'a' => 2],
            'alpha' => [['y' => 1, 'x' => 2], ['z' => 3]],
        ]);

        $this->assertSame(['alpha', 'zeta'], array_keys($document));
        $this->assertSame(['x', 'y'], array_keys($document['alpha'][0]));
        $this->assertSame(['a', 'b'], array_keys($document['zeta']));
        $this->assertSame([['x' => 2, 'y' => 1], ['z' => 3]], $document['alpha']);
    }

    public function test_render_writes_pretty_json_with_a_trailing_newline_and_empty_query_and_body_as_objects(): void
    {
        $recorder = new ContractRecorder($this->directory, update: false);

        $text = $recorder->render('sample__fixture', [
            'method' => 'get',
            'path' => '/users/11111111-2222-3333-4444-555555555555/details',
            'query' => [],
            'body' => [],
        ], ['status' => 200, 'body' => ['data' => []]]);

        $this->assertStringEndsWith("}\n", $text);
        $this->assertStringContainsString('"query": {}', $text);
        $this->assertStringContainsString('"body": {},', $text);
        $this->assertStringContainsString('"data": []', $text);
        $this->assertStringContainsString('"method": "GET"', $text);
        $this->assertStringContainsString('{uuid:1}', $text);
        $this->assertStringNotContainsString('11111111-2222', $text);
        $this->assertSame(['name', 'request', 'response'], array_keys(json_decode($text, true)));
    }

    public function test_render_is_deterministic_for_the_same_input(): void
    {
        $recorder = new ContractRecorder($this->directory, update: false);

        $this->assertSame(
            $recorder->render('sample__fixture', $this->request(), $this->response()),
            $recorder->render('sample__fixture', $this->request(), $this->response()),
        );
    }

    public function test_matching_fixture_passes(): void
    {
        $update = new ContractRecorder($this->directory, update: true);
        $update->assertContract('sample__fixture', $this->request(), $this->response());

        $verify = new ContractRecorder($this->directory, update: false);
        $verify->assertContract('sample__fixture', $this->request(), $this->response());

        $this->assertTrue(true);
    }

    public function test_mismatched_response_fails(): void
    {
        (new ContractRecorder($this->directory, update: true))
            ->assertContract('sample__fixture', $this->request(), $this->response());

        $changed = $this->response();
        $changed['body']['data'][0]['name'] = '別の名前';

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('実応答が一致しない');
        (new ContractRecorder($this->directory, update: false))
            ->assertContract('sample__fixture', $this->request(), $changed);
    }

    public function test_mismatched_request_fails(): void
    {
        (new ContractRecorder($this->directory, update: true))
            ->assertContract('sample__fixture', $this->request(), $this->response());

        $changed = $this->request();
        $changed['query']['per_page'] = 50;

        $this->expectException(AssertionFailedError::class);
        (new ContractRecorder($this->directory, update: false))
            ->assertContract('sample__fixture', $changed, $this->response());
    }

    public function test_missing_fixture_fails_when_not_updating(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('UPDATE_CONTRACTS=1 で生成');
        (new ContractRecorder($this->directory, update: false))
            ->assertContract('sample__missing', $this->request(), $this->response());
    }

    public function test_update_mode_writes_the_fixture_even_when_it_differs(): void
    {
        (new ContractRecorder($this->directory, update: true))
            ->assertContract('sample__fixture', $this->request(), $this->response());

        $changed = $this->response();
        $changed['status'] = 422;
        (new ContractRecorder($this->directory, update: true))
            ->assertContract('sample__fixture', $this->request(), $changed);

        $written = json_decode(file_get_contents($this->directory.'/sample__fixture.json'), true);
        $this->assertSame(422, $written['response']['status']);

        // 更新後は通常モードで一致する。
        (new ContractRecorder($this->directory, update: false))
            ->assertContract('sample__fixture', $this->request(), $changed);
        $this->assertTrue(true);
    }

    public function test_invalid_fixture_name_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ContractRecorder($this->directory, update: false))
            ->render('../escape', $this->request(), $this->response());
    }
}
