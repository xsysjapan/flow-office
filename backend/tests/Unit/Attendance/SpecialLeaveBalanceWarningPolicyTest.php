<?php

namespace Tests\Unit\Attendance;

use App\Domain\Attendance\Services\SpecialLeaveBalanceWarningPolicy;
use App\Models\AttendanceSpecialLeaveShortage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;

/**
 * 特別休暇の残数警告の判定(付与の要否が true の種別だけ)と文言。種別は Command で作り、勤怠側の読み取りビューから引く。
 * 残数不足の行は ReadModel なので、メモリ上のモデル(保存しない)で渡す。
 */
class SpecialLeaveBalanceWarningPolicyTest extends TestCase
{
    use CreatesSpecialLeaveTypes;
    use RefreshDatabase;

    private function shortageOf(string $typeId, string $requestId = ''): AttendanceSpecialLeaveShortage
    {
        return new AttendanceSpecialLeaveShortage([
            'usage_id' => (string) Str::uuid(),
            'user_id' => (string) Str::uuid(),
            'work_date' => '2026-08-10',
            'special_leave_request_id' => $requestId !== '' ? $requestId : (string) Str::uuid(),
            'special_leave_type_id' => $typeId,
            'used_days' => 1.0,
            'used_minutes' => null,
            'unallocated_days' => 1.0,
        ]);
    }

    public function test_only_the_types_that_require_a_grant_are_warned_and_the_message_shows_the_name(): void
    {
        $summer = $this->createSpecialLeaveType(['name' => '夏季休暇', 'is_active' => true, 'requires_grant' => true]);
        $condolence = $this->createSpecialLeaveType(['name' => '忌引休暇', 'is_active' => true, 'requires_grant' => false]);
        $requestId = (string) Str::uuid();

        $warnings = app(SpecialLeaveBalanceWarningPolicy::class)->warnings(collect([
            $this->shortageOf($condolence->id),
            $this->shortageOf($summer->id, $requestId),
        ]));

        $this->assertCount(1, $warnings);
        $this->assertSame($requestId, $warnings[0]['special_leave_request_id']);
        $this->assertSame($summer->id, $warnings[0]['special_leave_type_id']);
        $this->assertSame('夏季休暇', $warnings[0]['special_leave_type_name']);
        $this->assertSame('2026-08-10', $warnings[0]['used_on']);
        $this->assertSame(1.0, $warnings[0]['requested_days']);
        $this->assertSame('2026-08-10 の夏季休暇は付与残数不足のため、承認済みですが特別休暇残数へ消化反映されていません。', $warnings[0]['message']);
    }

    public function test_an_inactive_type_still_gives_its_name_in_the_warning(): void
    {
        $type = $this->createSpecialLeaveType(['name' => '無効になった夏季休暇', 'is_active' => false, 'requires_grant' => true]);

        $warnings = app(SpecialLeaveBalanceWarningPolicy::class)->warnings(collect([$this->shortageOf($type->id)]));

        $this->assertCount(1, $warnings);
        $this->assertSame('無効になった夏季休暇', $warnings[0]['special_leave_type_name']);
        $this->assertStringContainsString('無効になった夏季休暇', $warnings[0]['message']);
    }

    public function test_a_type_that_is_not_found_is_not_warned_and_the_id_is_never_shown(): void
    {
        $unknownId = (string) Str::uuid();

        $warnings = app(SpecialLeaveBalanceWarningPolicy::class)->warnings(collect([$this->shortageOf($unknownId)]));

        $this->assertSame([], $warnings, '付与の要否を判定できない行は警告しない(落ちない)');
    }

    public function test_the_message_never_contains_the_type_id(): void
    {
        $type = $this->createSpecialLeaveType(['name' => '夏季休暇', 'is_active' => true, 'requires_grant' => true]);

        $warnings = app(SpecialLeaveBalanceWarningPolicy::class)->warnings(collect([$this->shortageOf($type->id)]));

        $this->assertStringNotContainsString($type->id, $warnings[0]['message']);
    }

    public function test_no_shortage_gives_no_warning(): void
    {
        $this->assertSame([], app(SpecialLeaveBalanceWarningPolicy::class)->warnings(collect()));
    }
}
