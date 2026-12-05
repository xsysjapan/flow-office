<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * 原則1・2の検査: 申請種別(request_types)は RequestTypeProjector だけが書く(Controller・Seeder・テスト・運用コマンドが
 * RequestType の create/update や request_types への直接の insert/update/delete をしない)ことを、ソースの走査で確かめる。
 * 作成・更新は CreateRequestType・UpdateRequestType(Command)を使う(テストは tests/Support/CreatesRequestTypes)。
 *
 * 許可リスト(理由つき):
 * - Projector: 派生データの唯一の書き手。
 * - tests/Support/CreatesRequestTypes.php: 移行前の旧形式の行(イベント無し)を作る専用ヘルパー。
 * - MigrateRequestTypesCommandTest: 旧形式のデータを再現するため、request_types の id を整数へ戻す(一回限りの移行のテスト)。
 * - この検査自身。
 */
class RequestTypesWrittenOnlyByProjectorTest extends TestCase
{
    private const ALLOWED = [
        'app/Domain/Workflow/Projectors/RequestTypeProjector.php',
        'tests/Support/CreatesRequestTypes.php',
        'tests/Feature/EventSourcing/MigrateRequestTypesCommandTest.php',
        'tests/Unit/Architecture/RequestTypesWrittenOnlyByProjectorTest.php',
    ];

    private const PATTERNS = [
        '/\bRequestType::(?:query\(\)->)?(?:create|firstOrCreate|updateOrCreate|insert|upsert|forceCreate|firstOrNew)\b/',
        '/\bRequestType::query\(\)[^;]*->(?:update|delete|insert|upsert|increment|decrement)\(/',
        '/\bnew RequestType\b/',
        '/\bDB::table\(\s*[\'"]request_types[\'"]\s*\)[^;]*->(?:insert|insertGetId|insertOrIgnore|update|updateOrInsert|upsert|delete|truncate)\(/',
        '/[rR]equestType->(?:update|delete|save|fill|forceFill)\(/',
    ];

    public function test_only_the_projector_writes_request_types(): void
    {
        $root = dirname(__DIR__, 3);
        $violations = [];
        $scanned = 0;

        foreach (['app', 'database/seeders', 'tests'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $fileInfo) {
                if (! $fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($fileInfo->getPathname(), strlen($root) + 1);
                if (in_array($relative, self::ALLOWED, true)) {
                    continue;
                }
                $scanned++;
                $code = $this->codeWithoutComments($fileInfo->getPathname());
                foreach (self::PATTERNS as $pattern) {
                    if (preg_match($pattern, $code, $m) === 1) {
                        $violations[] = $relative.' に '.$m[0];
                    }
                }
            }
        }

        $this->assertGreaterThan(100, $scanned, '検査対象のファイルが少なすぎる(走査の設定が誤っている)');
        $this->assertSame([], $violations, "request_types を Projector 以外が書いている(CreateRequestType・UpdateRequestType を使う):\n".implode("\n", $violations));
    }

    public function test_the_checks_detect_a_direct_write(): void
    {
        $samples = [
            'RequestType::query()->create([]);',
            'RequestType::query()->firstOrCreate([]);',
            'RequestType::create([]);',
            'RequestType::query()->where(1)->update([]);',
            '$x = new RequestType;',
            "DB::table('request_types')->where('a', 1)->update([]);",
            '$requestType->update([]);',
            '$this->requestType->update([]);',
        ];
        foreach ($samples as $sample) {
            $matched = array_filter(self::PATTERNS, fn (string $pattern) => preg_match($pattern, $sample) === 1);
            $this->assertNotEmpty($matched, "検出されない: {$sample}");
        }
        $this->assertEmpty(array_filter(self::PATTERNS, fn (string $p) => preg_match($p, 'RequestType::query()->orderBy("name")->get();') === 1));
    }

    /** PHPのコメント(通常・docblock)を除いたコードの文字列。 */
    private function codeWithoutComments(string $file): string
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
