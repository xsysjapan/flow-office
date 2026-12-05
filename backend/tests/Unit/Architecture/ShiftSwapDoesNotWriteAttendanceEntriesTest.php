<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * 原則15(文脈間はイベントで連携する)の検査: 振替休日(ShiftSwap)文脈が、勤怠文脈の勤務予定
 * (EmployeeCalendarEntryAggregate・employee_calendar_entries)を書かないことを、ソースの走査で確かめる。
 * 承認時の勤務予定の入れ替えは勤怠文脈のReactor/Handler(SwapEmployeeSchedule)だけが行う
 * (変更セット 20261205-month-submit-guard-and-shiftswap-reactor)。
 *
 * - `EmployeeCalendarEntryAggregate` は ShiftSwap のどのファイルにも現れてはならない(集約を書く経路が無いこと)。
 * - `EmployeeCalendarEntry`(モデル)は、申請時の検証が読むだけの RequestShiftSwapHandler に限って許可する
 *   (既存の読み取り。docs/03-architecture.md 3.10)。他のファイルへ増やさない。
 * コメントは除いて検査する。
 */
class ShiftSwapDoesNotWriteAttendanceEntriesTest extends TestCase
{
    /** モデルの参照を許可する(読み取りのみの)ファイル。 */
    private const MODEL_READ_ALLOWED = ['Handlers/RequestShiftSwapHandler.php'];

    public function test_shift_swap_context_does_not_reference_the_calendar_entry_aggregate_or_write_the_model(): void
    {
        $root = dirname(__DIR__, 3).'/app/Domain/ShiftSwap';
        $scanned = 0;
        $violations = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($iterator as $fileInfo) {
            if (! $fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
                continue;
            }
            $scanned++;
            $relative = str_replace($root.'/', '', $fileInfo->getPathname());
            $code = $this->codeWithoutComments($fileInfo->getPathname());

            if (preg_match('/\bEmployeeCalendarEntryAggregate\b/', $code)) {
                $violations[] = "{$relative} に EmployeeCalendarEntryAggregate";
            }
            if (preg_match('/\bEmployeeCalendarEntry\b/', $code) && ! in_array($relative, self::MODEL_READ_ALLOWED, true)) {
                $violations[] = "{$relative} に EmployeeCalendarEntry";
            }
            if (in_array($relative, self::MODEL_READ_ALLOWED, true)
                && preg_match('/EmployeeCalendarEntry::query\(\)(?:(?!;).)*?->(?:create|update|delete|save|insert|upsert)\(/s', $code)) {
                $violations[] = "{$relative} が EmployeeCalendarEntry を書いている";
            }
        }

        $this->assertGreaterThan(0, $scanned, '検査対象のファイルが1つも見つからない(走査の設定が誤っている)');
        $this->assertSame([], $violations, "ShiftSwap文脈が勤怠の勤務予定を書いている(勤怠文脈のReactorに任せる):\n".implode("\n", $violations));
    }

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
