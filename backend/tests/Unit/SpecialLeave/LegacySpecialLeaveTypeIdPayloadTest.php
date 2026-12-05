<?php

namespace Tests\Unit\SpecialLeave;

use App\Domain\EventSourcing\Rebuild\EventRestorabilityChecker;
use App\Domain\SpecialLeave\Events\SpecialLeaveGrantRuleCreated;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequested;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestApproved;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestCancelled;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestResubmitted;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestReturned;
use App\Domain\SpecialLeaveAccount\Events\SpecialLeaveAccountGrantRegistered;
use App\Domain\SpecialLeaveAccount\Events\SpecialLeaveAccountUsageDesignated;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\EventSourcing\EventSerializers\EventSerializer;
use Tests\TestCase;

/**
 * 種別IDを持つ8つのイベントは、移行前の旧形式(種別IDが整数)も、移行後の形式(文字列・UUID)も読めること。
 * 読んだ後のプロパティは文字列(種別IDは文字列に正規化する)。
 * 移行前の旧イベントは stored_events に整数のまま残るため、この読み取りが無いと作り直しと再生が止まる。
 */
class LegacySpecialLeaveTypeIdPayloadTest extends TestCase
{
    private const DATE = '2026-10-01';

    /**
     * @return array<string, array{0: class-string, 1: string, 2: array<string, mixed>}>
     *                                                                              イベントの種類 => [クラス, 短い名前, 種別ID以外の項目]
     */
    public static function events(): array
    {
        return [
            'requested' => [SpecialLeaveRequested::class, 'special_leave.requested', [
                'userId' => 'u1', 'leaveType' => 'full', 'hours' => null, 'requestedDays' => 1.0, 'approverUserId' => 'a1',
                'reason' => null, 'requestGroupId' => null, 'targetDate' => self::DATE, 'dates' => [self::DATE],
            ]],
            'request_approved' => [SpecialLeaveRequestApproved::class, 'special_leave.request_approved', [
                'approvedByUserId' => 'a1', 'userId' => 'u1', 'targetDate' => self::DATE, 'requiresGrant' => true,
                'leaveType' => 'full', 'hours' => null, 'requestedDays' => 1.0,
            ]],
            'request_cancelled' => [SpecialLeaveRequestCancelled::class, 'special_leave.request_cancelled', [
                'cancelledByUserId' => 'a1', 'userId' => 'u1', 'targetDate' => self::DATE,
                'leaveType' => 'full', 'hours' => null, 'requestedDays' => 1.0, 'reason' => null,
            ]],
            'request_returned' => [SpecialLeaveRequestReturned::class, 'special_leave.request_returned', [
                'returnedByUserId' => 'a1', 'comment' => '差戻し', 'userId' => 'u1', 'targetDate' => self::DATE,
                'leaveType' => 'full', 'hours' => null, 'requestedDays' => 1.0,
            ]],
            'request_resubmitted' => [SpecialLeaveRequestResubmitted::class, 'special_leave.request_resubmitted', [
                'resubmittedByUserId' => 'u1', 'userId' => 'u1', 'targetDate' => self::DATE,
                'leaveType' => 'full', 'hours' => null, 'requestedDays' => 1.0, 'approverUserId' => 'a1',
                'reason' => null, 'requestGroupId' => null,
            ]],
            'grant_rule_created' => [SpecialLeaveGrantRuleCreated::class, 'special_leave_grant_rule.created', [
                'name' => '付与ルール', 'workStyleId' => null, 'minAttendanceRate' => 80, 'firstGrantAfterMonths' => 0,
                'grantCycleMonths' => 12, 'expiresAfterMonths' => null, 'isActive' => true,
                'steps' => [['continuous_service_months' => 0, 'grant_days' => 1]], 'actorUserId' => null,
            ]],
            'grant_registered' => [SpecialLeaveAccountGrantRegistered::class, 'special_leave_account.grant_registered', [
                'grantId' => 'g1', 'grantedOn' => self::DATE, 'expiresOn' => null, 'grantedDays' => 5.0,
                'grantReason' => null, 'userId' => 'u1',
            ]],
            'usage_designated' => [SpecialLeaveAccountUsageDesignated::class, 'special_leave_account.usage_designated', [
                'usageId' => 'us1', 'requestId' => 'r1', 'usedOn' => self::DATE, 'usageType' => 'full',
                'usedDays' => 1.0, 'usedMinutes' => null, 'userId' => 'u1',
            ]],
        ];
    }

    /**
     * @param  class-string  $class
     * @param  array<string, mixed>  $others
     */
    private function deserialize(string $class, array $others, mixed $typeId): object
    {
        return app(EventSerializer::class)->deserialize($class, json_encode([...$others, 'specialLeaveTypeId' => $typeId], JSON_THROW_ON_ERROR), 1, null);
    }

    #[DataProvider('events')]
    public function test_a_legacy_integer_type_id_is_read_as_a_string(string $class, string $shortName, array $others): void
    {
        $event = $this->deserialize($class, $others, 3);

        $this->assertSame('3', $event->specialLeaveTypeId, $shortName);
    }

    #[DataProvider('events')]
    public function test_a_uuid_type_id_is_read_as_is(string $class, string $shortName, array $others): void
    {
        $uuid = '0190a7c4-1111-4222-8333-444455556666';

        $event = $this->deserialize($class, $others, $uuid);

        $this->assertSame($uuid, $event->specialLeaveTypeId, $shortName);
    }

    #[DataProvider('events')]
    public function test_the_restorability_checker_accepts_the_legacy_integer_payload(string $class, string $shortName, array $others): void
    {
        $row = [
            'id' => 1, 'aggregate_uuid' => 'a1', 'aggregate_version' => 1, 'event_version' => 1,
            'event_class' => $shortName, 'event_properties' => [...$others, 'specialLeaveTypeId' => 3],
            'meta_data' => [], 'created_at' => '2026-09-01 10:00:00',
        ];

        $this->assertSame([], (new EventRestorabilityChecker)->checkRows([$row]), $shortName);
    }

    public function test_the_nullable_type_id_of_the_request_events_keeps_null(): void
    {
        $events = self::events();

        foreach (['request_approved', 'request_cancelled', 'request_returned', 'request_resubmitted'] as $key) {
            [$class, , $others] = $events[$key];

            $this->assertNull($this->deserialize($class, $others, null)->specialLeaveTypeId, $key);
        }
    }
}
