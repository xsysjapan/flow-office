<?php

namespace App\UseCases\Attendance;

use App\UseCases\Ports\BackendPort;

/**
 * 時刻を指定した打刻(利用者が指定した時刻で記録する。is_time_specified=true)。打刻の判定・記録はbackendが行う
 * (POST /attendance-punches。未来時刻・矛盾の扱いはbackend)。日次勤怠への反映の結果は応答に含まれないため、
 * 利用者には get_my_attendance_day で確認するよう案内する。
 */
class RecordTimedPunch
{
    public const MESSAGE = '記録した。日次勤怠への反映は get_my_attendance_day で確認する(提出済みの月は反映されない)。';

    public function __construct(private readonly BackendPort $backend) {}

    /**
     * @return array{punch: mixed, message: string}
     */
    public function handle(string $punchType, string $punchedAt, ?string $workDate): array
    {
        $punch = $this->backend->post('/attendance-punches', [
            // 勤務日は省略時 punched_at の日付(オフセットの付いた日付部分)にする。
            'work_date' => $workDate ?? substr($punchedAt, 0, 10),
            'punch_type' => $punchType,
            'punched_at' => $punchedAt,
        ]);

        return ['punch' => $punch, 'message' => self::MESSAGE];
    }
}
