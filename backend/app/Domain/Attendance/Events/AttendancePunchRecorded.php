<?php

namespace App\Domain\Attendance\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * attendance_punch.recorded
 *
 * AttendancePunchProjectorが行の新規作成自体を担当する。
 */
class AttendancePunchRecorded extends ShouldBeStored
{
    public function __construct(
        public readonly string $userId,
        public readonly string $workDate,
        public readonly string $punchType,
        public readonly string $punchedAt,
        public readonly string $source,
        public readonly bool $isOffline,
        public readonly ?string $note = null,
        public readonly ?string $deviceId = null,
        public readonly ?string $authenticationKeyId = null,
        public readonly ?string $actorUserId = null,
        public readonly ?string $idempotencyKey = null,
        public readonly ?string $requestId = null,
        // 過去イベントには無いため末尾・nullable・既定nullにする(復元を壊さない)。
        public readonly ?string $integrationId = null,
        // 過去イベントには無いため末尾・nullable・既定nullにする(null=旧データで判別不能。変更セット 20261224-punch-time-specified)。
        public readonly ?bool $isTimeSpecified = null,
    ) {}
}
