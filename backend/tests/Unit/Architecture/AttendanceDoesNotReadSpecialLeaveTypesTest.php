<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * 原則15(文脈間はイベントで連携する)の検査: 勤怠・Exportは特別休暇の種別の表(special_leave_types・SpecialLeaveType)を
 * 読まず、勤怠側の読み取りビュー(attendance_special_leave_types・AttendanceSpecialLeaveType)だけを読むことを、
 * ソースの走査で確かめる(変更セット 20261205-attendance-special-leave-type-view)。
 *
 * 対象は勤怠の文脈(app/Domain/Attendance)・Export(app/Domain/Export)と、勤怠のHTTP・リソース・コンソールの
 * ファイル。コメントは除いて検査する。
 */
class AttendanceDoesNotReadSpecialLeaveTypesTest extends TestCase
{
    /** 特別休暇の種別の表・モデルを指す記述(単語の境界で一致させ、AttendanceSpecialLeaveType 等は誤検知しない)。 */
    private const FORBIDDEN_PATTERN = '/\bSpecialLeaveType\b|\bspecial_leave_types\b/';

    /** 検査対象のファイル(app/ からの相対パスの glob)。 */
    private const SCANNED_GLOBS = [
        'Domain/Attendance/**/*.php',
        'Domain/Export/**/*.php',
        'Http/Controllers/Api/Attendance*.php',
        'Http/Resources/Attendance*.php',
        'Console/Commands/*Attendance*.php',
    ];

    public function test_attendance_and_export_do_not_read_the_special_leave_type_table(): void
    {
        $appRoot = dirname(__DIR__, 3).'/app';
        $files = $this->scannedFiles($appRoot);
        $violations = [];

        // 走査の設定が正しいこと(検査対象の代表的なファイルが含まれる)。
        $relatives = array_map(fn (string $file): string => str_replace($appRoot.'/', '', $file), $files);
        $this->assertContains('Domain/Attendance/Services/MonthlyOvertimeCalculator.php', $relatives);
        $this->assertContains('Domain/Export/Services/AttendanceExcelBuilder.php', $relatives);
        $this->assertContains('Http/Controllers/Api/AttendanceController.php', $relatives);
        $this->assertContains('Domain/Attendance/Services/SpecialLeaveBalanceWarningPolicy.php', $relatives);

        foreach ($files as $file) {
            if (preg_match(self::FORBIDDEN_PATTERN, $this->codeWithoutComments($file), $match) === 1) {
                $violations[] = str_replace($appRoot.'/', '', $file).' に '.$match[0];
            }
        }

        $this->assertSame([], $violations, "勤怠・Exportが特別休暇の種別の表を読んでいる(勤怠側の読み取りビュー AttendanceSpecialLeaveType を読む):\n".implode("\n", $violations));
    }

    /**
     * @return list<string>
     */
    private function scannedFiles(string $appRoot): array
    {
        $files = [];
        foreach (self::SCANNED_GLOBS as $pattern) {
            if (str_contains($pattern, '**')) {
                $base = $appRoot.'/'.explode('/**', $pattern)[0];
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base));
                foreach ($iterator as $fileInfo) {
                    if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                        $files[] = $fileInfo->getPathname();
                    }
                }

                continue;
            }

            foreach (glob($appRoot.'/'.$pattern) ?: [] as $file) {
                $files[] = $file;
            }
        }

        $files = array_values(array_unique($files));
        $this->assertGreaterThan(0, count($files), '検査対象のファイルが1つも見つからない(走査の設定が誤っている)');

        return $files;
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
