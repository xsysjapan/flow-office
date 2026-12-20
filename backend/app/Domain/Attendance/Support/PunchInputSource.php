<?php

namespace App\Domain\Attendance\Support;

use App\Support\OperationContext;
use LogicException;

/**
 * 打刻の入力元(attendance_punches.source)と連携行(integration_id)を、操作の文脈から決める。
 * リクエストの申告値は使わない(変更セット 20261220-input-source-display 決定1・3)。
 * 決定はここ1か所で行い、RecordAttendancePunchHandlerから呼ぶ。
 *
 * - web → `web`
 * - integration → `integration:<client_type>`(client_typeが無い限定トークンは`integration`)
 * - device → `device:<device_type>`
 * - system(CLI・キューのジョブ等、HTTPリクエストの外) → `system`
 *
 * リクエストを落とす方が害が大きいため、system文脈の打刻は例外にせず`system`として記録する。
 */
final class PunchInputSource
{
    public const WEB = 'web';

    public const INTEGRATION = 'integration';

    public const DEVICE_PREFIX = 'device:';

    public const SYSTEM = 'system';

    private function __construct(
        public readonly string $source,
        public readonly ?string $integrationId,
    ) {}

    /**
     * @param  string|null  $deviceType  operation.routeがdeviceのときの端末種別(devices.device_type)
     */
    public static function from(OperationContext $context, ?string $deviceType): self
    {
        return match ($context->operationRoute) {
            OperationContext::ROUTE_WEB => new self(self::WEB, null),
            OperationContext::ROUTE_INTEGRATION => new self(
                $context->integrationClientType === null
                    ? self::INTEGRATION
                    : self::INTEGRATION.':'.$context->integrationClientType,
                $context->integrationId,
            ),
            OperationContext::ROUTE_DEVICE => self::forDevice($deviceType),
            OperationContext::ROUTE_SYSTEM => new self(self::SYSTEM, null),
            default => throw new LogicException('未定義の操作経路から打刻が記録されようとしました: '.$context->operationRoute),
        };
    }

    private static function forDevice(?string $deviceType): self
    {
        // 端末打刻は認証済みのDeviceを文脈に持つため、通常は端末種別が引ける。引けないのは
        // 端末が打刻の途中で削除された等の通常起こらない状態のみ。推測の値を記録せず例外にする。
        if ($deviceType === null || $deviceType === '') {
            throw new LogicException('端末からの打刻ですが、端末種別を取得できませんでした(通常は起こらない)。');
        }

        return new self(self::DEVICE_PREFIX.$deviceType, null);
    }
}
