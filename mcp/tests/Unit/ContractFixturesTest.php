<?php

namespace Tests\Unit;

use App\Mcp\Support\BackendApiClient;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\ExpectationFailedException;
use RuntimeException;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * 契約フィクスチャの読み込み・正規化・照合(ContractFixtures)のユニットテスト。
 * 実フィクスチャ(backend/tests/Contracts/mcp)は使わず、テスト内で作った一時フィクスチャを使う。
 */
class ContractFixturesTest extends TestCase
{
    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    private const OTHER = '0190F1E2-0000-7000-8000-00000000000A';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/contract-fixtures-test-'.uniqid();
        mkdir($this->dir);
        ContractFixtures::$directory = $this->dir;
    }

    protected function tearDown(): void
    {
        ContractFixtures::$directory = null;
        array_map('unlink', glob($this->dir.'/*.json') ?: []);
        rmdir($this->dir);

        parent::tearDown();
    }

    private function writeFixture(string $name, array $fixture): void
    {
        file_put_contents($this->dir.'/'.$name.'.json', json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    }

    public function test_load_reads_the_fixture_named_in_the_contract_directory(): void
    {
        $this->writeFixture('sample', ['name' => 'sample', 'request' => ['method' => 'GET', 'path' => '/x']]);

        $this->assertSame(['name' => 'sample', 'request' => ['method' => 'GET', 'path' => '/x']], ContractFixtures::load('sample'));
    }

    public function test_load_throws_when_the_fixture_is_missing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('契約フィクスチャが見つかりません');

        ContractFixtures::load('does_not_exist');
    }

    public function test_the_default_directory_points_to_backend_contracts(): void
    {
        ContractFixtures::$directory = null;

        $this->assertStringEndsWith('/backend/tests/Contracts/mcp', ContractFixtures::directory());
    }

    public function test_normalize_numbers_uuids_by_first_appearance_after_sorting_keys(): void
    {
        $value = [
            'b' => ['x' => self::OTHER],
            'a' => self::APPROVER,
            'c' => [self::OTHER, self::APPROVER],
        ];

        // キーをアルファベット順に並べてから、出現順に番号を振る(a → b.x → c)。
        $this->assertSame([
            'a' => '{uuid:1}',
            'b' => ['x' => '{uuid:2}'],
            'c' => ['{uuid:2}', '{uuid:1}'],
        ], ContractFixtures::normalize($value));
    }

    public function test_normalize_replaces_uuids_embedded_in_a_path_and_shares_the_map(): void
    {
        $map = [];
        $path = ContractFixtures::normalize('/users/'.self::APPROVER.'/x', $map);

        $this->assertSame('/users/{uuid:1}/x', $path);
        $this->assertSame('{uuid:1}', ContractFixtures::normalize(self::APPROVER, $map));
        $this->assertSame(['0190a1b2-0000-7000-8000-000000000007' => 1], $map);
    }

    public function test_normalize_replaces_iso8601_datetimes_but_keeps_other_values(): void
    {
        $value = [
            'submitted_at' => '2026-11-30T09:00:00.000000Z',
            'offset' => '2026-11-30T09:00:00+09:00',
            'date' => '2026-11-30',
            'count' => 3,
            'flag' => false,
            'nothing' => null,
            'text' => '勤怠',
        ];

        $this->assertSame([
            'count' => 3,
            'date' => '2026-11-30',
            'flag' => false,
            'nothing' => null,
            'offset' => '{datetime}',
            'submitted_at' => '{datetime}',
            'text' => '勤怠',
        ], ContractFixtures::normalize($value));
    }

    public function test_assert_request_matches_passes_when_the_sent_request_is_the_same(): void
    {
        $this->writeFixture('submit', [
            'name' => 'submit',
            'request' => ['method' => 'POST', 'path' => '/attendance/months/2026-11/submit', 'query' => [], 'body' => ['approver_user_id' => '{uuid:1}']],
            'response' => ['status' => 200, 'body' => ['status' => 'submitted']],
        ]);
        Http::fake(['*' => Http::response(['status' => 'submitted'], 200)]);

        (new BackendApiClient('token'))->post('/attendance/months/2026-11/submit', ['approver_user_id' => self::APPROVER]);

        $sent = Http::recorded()[0][0];
        ContractFixtures::assertRequestMatches($sent, 'submit');
        $this->assertTrue(true);
    }

    public function test_assert_request_matches_fails_when_the_body_differs(): void
    {
        // 整数の承認者IDを送っていた旧実装の形(UUIDの契約と一致しない)。
        $this->writeFixture('submit', [
            'name' => 'submit',
            'request' => ['method' => 'POST', 'path' => '/attendance/months/2026-11/submit', 'query' => [], 'body' => ['approver_user_id' => '{uuid:1}']],
        ]);
        Http::fake(['*' => Http::response([], 200)]);

        (new BackendApiClient('token'))->post('/attendance/months/2026-11/submit', ['approver_user_id' => 7]);

        $this->expectException(ExpectationFailedException::class);
        ContractFixtures::assertRequestMatches(Http::recorded()[0][0], 'submit');
    }

    public function test_assert_request_matches_fails_when_the_method_or_path_differs(): void
    {
        $this->writeFixture('clock', [
            'name' => 'clock',
            'request' => ['method' => 'POST', 'path' => '/attendance/clock-in', 'query' => [], 'body' => []],
        ]);
        Http::fake(['*' => Http::response([], 200)]);

        (new BackendApiClient('token'))->get('/attendance/clock-in');

        $this->expectException(ExpectationFailedException::class);
        ContractFixtures::assertRequestMatches(Http::recorded()[0][0], 'clock');
    }

    public function test_assert_request_matches_compares_the_query_string(): void
    {
        $this->writeFixture('search', [
            'name' => 'search',
            'request' => ['method' => 'GET', 'path' => '/users/search', 'query' => ['q' => '田中', 'per_page' => '20'], 'body' => []],
        ]);
        Http::fake(['*' => Http::response(['data' => []], 200)]);

        (new BackendApiClient('token'))->get('/users/search', ['q' => '田中', 'per_page' => 20]);

        ContractFixtures::assertRequestMatches(Http::recorded()[0][0], 'search');
        $this->assertTrue(true);
    }

    /** @return list<string> backend/tests/Contracts/mcp の実フィクスチャ(全件) */
    private function realFixtureFiles(): array
    {
        ContractFixtures::$directory = null;
        $files = glob(ContractFixtures::directory().'/*.json') ?: [];
        $this->assertCount(13, $files, '契約フィクスチャが13個ある前提が崩れている(backend/tests/Contracts/mcp)');

        return $files;
    }

    public function test_real_fixture_request_and_response_are_unchanged_by_normalize(): void
    {
        foreach ($this->realFixtureFiles() as $file) {
            $fixture = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

            foreach (['request', 'response'] as $part) {
                $this->assertSame(
                    $fixture[$part],
                    ContractFixtures::normalize($fixture[$part]),
                    basename($file).' の '.$part.' を正規化すると値が変わる(冪等でない)',
                );
            }
        }
    }

    public function test_real_fixture_keys_are_sorted_at_every_level(): void
    {
        foreach ($this->realFixtureFiles() as $file) {
            $this->assertKeysSorted(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), basename($file));
        }
    }

    public function test_real_fixture_uuid_placeholders_are_numbered_from_one_in_order_of_appearance(): void
    {
        foreach ($this->realFixtureFiles() as $file) {
            preg_match_all('/\{uuid:(\d+)\}/', (string) file_get_contents($file), $matches);

            $firstAppearances = [];
            foreach ($matches[1] as $number) {
                if (! in_array((int) $number, $firstAppearances, true)) {
                    $firstAppearances[] = (int) $number;
                }
            }

            $expected = $firstAppearances === [] ? [] : range(1, count($firstAppearances));
            $this->assertSame($expected, $firstAppearances, basename($file).' の {uuid:N} が出現順に1から連番でない');
        }
    }

    private function assertKeysSorted(mixed $value, string $where): void
    {
        if (! is_array($value)) {
            return;
        }

        if (! array_is_list($value)) {
            $keys = array_map('strval', array_keys($value));
            $sorted = $keys;
            sort($sorted, SORT_STRING);
            $this->assertSame($sorted, $keys, "キーが辞書順でない: {$where}");
        }

        foreach ($value as $key => $item) {
            $this->assertKeysSorted($item, $where.'.'.$key);
        }
    }
}
