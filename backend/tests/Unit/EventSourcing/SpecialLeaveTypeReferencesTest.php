<?php

namespace Tests\Unit\EventSourcing;

use App\Domain\EventSourcing\Rebuild\SpecialLeaveTypeReferences;
use PHPUnit\Framework\TestCase;

/**
 * 種別IDのpayloadの位置と、数字の種別IDの読み替え規則(移行の書き換えの規則。変更セット 20261129-special-leave-type-events 論点3の補足)。
 * null とUUIDは触らない。数字は `$map` で読み替える(対応表に無い数字は呼び出し側が止める)。
 */
class SpecialLeaveTypeReferencesTest extends TestCase
{
    private const UUID = '0190a7c4-1111-4222-8333-444455556666';

    private function toUuid(mixed $value): mixed
    {
        return $value === '1' || $value === 1 ? 'UUID-1' : $value;
    }

    public function test_the_top_level_type_id_of_the_type_events_is_read_and_rewritten(): void
    {
        $payload = ['specialLeaveTypeId' => 1, 'userId' => 'u1'];

        $this->assertSame([1], SpecialLeaveTypeReferences::values('special_leave.requested', $payload));
        $this->assertSame(['specialLeaveTypeId' => 'UUID-1', 'userId' => 'u1'], SpecialLeaveTypeReferences::rewrite('special_leave.requested', $payload, fn ($v) => $this->toUuid($v)));
    }

    public function test_a_string_id_and_a_uuid_are_read_and_only_the_number_is_rewritten(): void
    {
        $this->assertSame(['specialLeaveTypeId' => 'UUID-1'], SpecialLeaveTypeReferences::rewrite('special_leave_grant_rule.created', ['specialLeaveTypeId' => '1'], fn ($v) => $this->toUuid($v)));
        $this->assertNull(SpecialLeaveTypeReferences::rewrite('special_leave_grant_rule.created', ['specialLeaveTypeId' => self::UUID], fn ($v) => $this->toUuid($v)), 'UUIDは触らない(変わらなければnull)');
    }

    public function test_a_nullable_id_stays_null(): void
    {
        $this->assertSame([null], SpecialLeaveTypeReferences::values('special_leave.request_approved', ['specialLeaveTypeId' => null]));
        $this->assertNull(SpecialLeaveTypeReferences::rewrite('special_leave.request_approved', ['specialLeaveTypeId' => null], fn ($v) => $this->toUuid($v)));
    }

    public function test_the_drafted_form_data_is_read_only_for_a_special_leave_request(): void
    {
        $special = ['subjectType' => 'special_leave_request', 'formData' => ['special_leave_type_id' => '2', 'leave_type' => 'full']];
        $this->assertSame(['2'], SpecialLeaveTypeReferences::values('workflow_request.drafted', $special));
        $this->assertSame(
            ['subjectType' => 'special_leave_request', 'formData' => ['special_leave_type_id' => 'UUID-2', 'leave_type' => 'full']],
            SpecialLeaveTypeReferences::rewrite('workflow_request.drafted', $special, fn ($v) => $v === '2' ? 'UUID-2' : $v),
        );

        $other = ['subjectType' => 'paid_leave_request', 'formData' => ['special_leave_type_id' => '2']];
        $this->assertSame([], SpecialLeaveTypeReferences::values('workflow_request.drafted', $other), '特別休暇の申請以外は読まない');
        $this->assertNull(SpecialLeaveTypeReferences::rewrite('workflow_request.drafted', $other, fn ($v) => 'X'));
    }

    public function test_other_events_are_not_concerned(): void
    {
        $this->assertFalse(SpecialLeaveTypeReferences::concerns('special_leave_type.created'));
        $this->assertSame([], SpecialLeaveTypeReferences::values('special_leave_type.created', ['specialLeaveTypeId' => 1]));
        $this->assertNull(SpecialLeaveTypeReferences::rewrite('special_leave_type.created', ['specialLeaveTypeId' => 1], fn ($v) => 'X'));
    }
}
