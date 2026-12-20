<?php

namespace App\Support;

/**
 * 1回の操作(HTTPリクエスト・CLI・ジョブ)の入力元(操作経路)。
 *
 * 申告値ではなく認証情報から決め(OperationContextResolver)、stored_eventsのmeta_dataへ
 * 記録する(OperationContextStoredEventRepository)。文脈が無い操作は`system`。
 * 値の無いキーは meta_data に書かない。
 */
final class OperationContext
{
    public const ROUTE_WEB = 'web';

    public const ROUTE_INTEGRATION = 'integration';

    public const ROUTE_DEVICE = 'device';

    public const ROUTE_SYSTEM = 'system';

    private function __construct(
        public readonly string $operationRoute,
        public readonly ?string $integrationId = null,
        public readonly ?string $integrationClientType = null,
        public readonly ?string $deviceId = null,
    ) {}

    public static function web(): self
    {
        return new self(self::ROUTE_WEB);
    }

    /**
     * 連携トークンによる操作。連携行が引けない限定トークンは$integrationId・$clientTypeをnullにする。
     */
    public static function integration(?string $integrationId, ?string $clientType): self
    {
        return new self(self::ROUTE_INTEGRATION, $integrationId, $clientType);
    }

    public static function device(string $deviceId): self
    {
        return new self(self::ROUTE_DEVICE, deviceId: $deviceId);
    }

    public static function system(): self
    {
        return new self(self::ROUTE_SYSTEM);
    }

    /**
     * @return array<string, string>
     */
    public function toMetaData(): array
    {
        return array_filter([
            'operation_route' => $this->operationRoute,
            'integration_id' => $this->integrationId,
            'integration_client_type' => $this->integrationClientType,
            'device_id' => $this->deviceId,
        ], fn (?string $value) => $value !== null);
    }
}
