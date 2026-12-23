<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * 休暇の読み取りQuery(本人の残数の合成を含む)の境界の検査(原則15・原則16)。
 *
 * - 対象: 休暇の各文脈の Queries/ と、休暇の共通の期限判定(Leave/Support/LeaveGrantExpiry)、休暇横断の合成(app/Queries/Leave)。
 * - 他の文脈(勤怠・ワークフロー・通知・業務タスク)のテーブル・モデルを参照しない。
 * - 読み取り専用: 書き込み・Command dispatch・イベントの追記をしない。
 * コメントは除いて検査する。
 */
class LeaveQueriesReadOnlyTest extends TestCase
{
    /** 対象ディレクトリ(backend/app からの相対)。 */
    private const SCANNED = [
        'Domain/PaidLeave/Queries',
        'Domain/SpecialLeave/Queries',
        'Domain/CompensatoryLeave/Queries',
        'Domain/Leave/Support/LeaveGrantExpiry.php',
        'Queries/Leave',
    ];

    /** 他の文脈のテーブル・モデル・サービスを指す記述。 */
    private const FORBIDDEN_OTHER_CONTEXTS = [
        'WorkflowRequest', 'workflow_requests', 'request_types', 'RequestType',
        'Attendance', 'attendance_', 'EmployeeCalendarEntry', 'employee_calendar_entries',
        'Notification', 'notifications', 'BackOffice', 'back_office', 'ShiftSwap', 'shift_swap',
        'Asset', 'ExpenseClaim', 'Device', 'PaidLeaveSchedule',
    ];

    /** 読み取り専用であることを壊す記述(書き込み・Command・イベントの追記)。 */
    private const FORBIDDEN_WRITES = [
        '->update(', '->create(', '->save(', '->delete(', '->insert(', '->forceDelete(',
        '->increment(', '->decrement(', '->upsert(', 'updateOrCreate(', 'firstOrCreate(',
        'CommandBus', '->dispatch(', 'stored_events', 'StoredEvent', 'DB::statement', 'DB::insert', 'DB::update', 'DB::delete',
    ];

    public function test_leave_queries_scan_files_exist(): void
    {
        $this->assertNotEmpty($this->files(), '検査対象のファイルが1つも見つからない(走査の設定が誤っている)');
    }

    public function test_leave_queries_do_not_read_other_contexts(): void
    {
        $violations = $this->violations(self::FORBIDDEN_OTHER_CONTEXTS);

        $this->assertSame([], $violations, "休暇のQueryが他の文脈のテーブル・モデルを参照している:\n".implode("\n", $violations));
    }

    public function test_leave_queries_are_read_only(): void
    {
        $violations = $this->violations(self::FORBIDDEN_WRITES);

        $this->assertSame([], $violations, "休暇の読み取りQueryが書き込みをしている(Projection・イベントを直接書かない):\n".implode("\n", $violations));
    }

    /** @return list<string> */
    private function violations(array $needles): array
    {
        $appRoot = dirname(__DIR__, 3).'/app';
        $violations = [];
        foreach ($this->files() as $file) {
            $code = $this->codeWithoutComments($file);
            foreach ($needles as $needle) {
                if (str_contains($code, $needle)) {
                    $violations[] = str_replace($appRoot.'/', '', $file).' に '.$needle;
                }
            }
        }

        return $violations;
    }

    /** @return list<string> */
    private function files(): array
    {
        $appRoot = dirname(__DIR__, 3).'/app';
        $files = [];
        foreach (self::SCANNED as $relative) {
            $path = $appRoot.'/'.$relative;
            if (is_file($path)) {
                $files[] = $path;

                continue;
            }
            if (is_dir($path)) {
                foreach (glob($path.'/*.php') ?: [] as $file) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    private function codeWithoutComments(string $file): string
    {
        $code = '';
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= $token[1];
            } else {
                $code .= $token;
            }
        }

        return $code;
    }
}
