<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * 自分の情報の総合(GET /me/overview)の境界の検査(原則15・原則16)。
 *
 * - 対象: 合成(app/Queries/Overview)と入口(MyOverviewController)。
 * - 他の文脈のモデル・テーブルを直接参照しない。各文脈の読み取りは各文脈の Queries/ を呼ぶ。
 * - 読み取り専用: 書き込み・Command dispatch・イベントの追記をしない。
 * コメントは除いて検査する。
 */
class MyOverviewDoesNotReadOtherContextsTest extends TestCase
{
    /** 対象(backend/app からの相対)。 */
    private const SCANNED = [
        'Queries/Overview',
        'Http/Controllers/Api/MyOverviewController.php',
    ];

    /** 他の文脈のモデル・テーブルを指す記述(単語の境界で一致させる)。 */
    private const FORBIDDEN_PATTERN = '/\b(WorkflowRequest|workflow_requests|RequestType|request_types|Notification|BackOfficeTask|backoffice_tasks|AttendanceDay|attendance_days|AttendanceMonth|attendance_months|AttendanceBreak|attendance_breaks|PaidLeaveGrant|paid_leave_grants|SpecialLeaveGrant|special_leave_grants|SpecialLeaveType|special_leave_types|CompensatoryLeaveGrant|compensatory_leave_grants|EmployeeCalendarEntry|employee_calendar_entries)\b/';

    /** 読み取り専用であることを壊す記述。 */
    private const FORBIDDEN_WRITES = [
        '->update(', '->create(', '->save(', '->delete(', '->insert(', '->forceDelete(',
        '->increment(', '->decrement(', '->upsert(', 'updateOrCreate(', 'firstOrCreate(',
        'CommandBus', '->dispatch(', 'stored_events', 'StoredEvent', 'DB::statement', 'DB::insert', 'DB::update', 'DB::delete',
    ];

    public function test_scan_targets_exist(): void
    {
        $this->assertNotEmpty($this->files(), '検査対象のファイルが1つも見つからない(走査の設定が誤っている)');
    }

    public function test_overview_does_not_reference_other_contexts_models_or_tables(): void
    {
        $violations = [];
        foreach ($this->files() as $file) {
            // use 文(名前空間の区切りとしての一致)と、ブロック名の文字列(notifications)は対象外にする。
            $code = preg_replace('/^use [^;]+;$/m', '', $this->codeWithoutComments($file));
            if (preg_match_all(self::FORBIDDEN_PATTERN, $code, $matches)) {
                foreach (array_unique($matches[0]) as $name) {
                    $violations[] = $this->relative($file).' に '.$name;
                }
            }
        }

        $this->assertSame([], $violations, "自分の情報の総合が他の文脈のモデル・テーブルを参照している(各文脈のQueryを呼ぶ):\n".implode("\n", $violations));
    }

    public function test_overview_is_read_only(): void
    {
        $violations = [];
        foreach ($this->files() as $file) {
            $code = $this->codeWithoutComments($file);
            foreach (self::FORBIDDEN_WRITES as $needle) {
                if (str_contains($code, $needle)) {
                    $violations[] = $this->relative($file).' に '.$needle;
                }
            }
        }

        $this->assertSame([], $violations, "自分の情報の総合が書き込みをしている:\n".implode("\n", $violations));
    }

    /** @return list<string> */
    private function files(): array
    {
        $appRoot = $this->appRoot();
        $files = [];
        foreach (self::SCANNED as $path) {
            $full = $appRoot.'/'.$path;
            if (is_file($full)) {
                $files[] = $full;

                continue;
            }
            if (is_dir($full)) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($full));
                foreach ($iterator as $fileInfo) {
                    if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                        $files[] = $fileInfo->getPathname();
                    }
                }
            }
        }

        return $files;
    }

    private function appRoot(): string
    {
        return dirname(__DIR__, 3).'/app';
    }

    private function relative(string $file): string
    {
        return str_replace($this->appRoot().'/', '', $file);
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
