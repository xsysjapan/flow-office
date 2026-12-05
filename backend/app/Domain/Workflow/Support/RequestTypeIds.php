<?php

namespace App\Domain\Workflow\Support;

use Ramsey\Uuid\Uuid;

/**
 * 申請種別(request_types)のID(UUID)の決め方。IDは `code` から決まる(uuid5。環境によらず同じ)。
 * 名前空間は Uuid::NAMESPACE_URL、名前は 'request-type:'.$code に固定し、将来変更しない
 * (変えると既存の集約IDと一致しなくなる)。`code` は作成後に変更できない
 * (docs/changesets/20261205-request-type-events/spec.md 論点1)。
 */
final class RequestTypeIds
{
    public const NAME_PREFIX = 'request-type:';

    public static function uuid(string $code): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, self::NAME_PREFIX.$code)->toString();
    }
}
