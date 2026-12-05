<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * 特別休暇の種別の旧い連番のIDを、移行の後のUUIDへ読み替える規則(変更セット 20261129-special-leave-type-events 論点3の補足)。
 *
 * - 移行後の種別の集約IDは uuid5(NAMESPACE_URL, 'special-leave-type:<旧ID>')。
 * - 旧い連番(数字の文字列)は、その種別が移行済み(uuid5 の `special_leave_type.created` がある)なら uuid5 に読み替え、
 *   無ければ数字のまま(移行の前)。付与ルールの移行と種別の移行のどちらが先でも同じ最終状態になるよう、この規則だけで決める。
 */
final class SpecialLeaveTypeIds
{
    public const NAMESPACE = 'special-leave-type';

    public const CREATED = 'special_leave_type.created';

    public static function uuid5(string $legacyId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, self::NAMESPACE.':'.$legacyId)->toString();
    }

    /** 旧い連番(整数、または数字だけの文字列)か。 */
    public static function isLegacyNumber(mixed $id): bool
    {
        return is_int($id) || (is_string($id) && $id !== '' && ctype_digit($id));
    }

    /** 旧い連番の種別が移行済み(uuid5 の created がある)か。 */
    public static function isMigrated(string $legacyId): bool
    {
        return DB::table('stored_events')
            ->where('aggregate_uuid', self::uuid5($legacyId))
            ->where('event_class', self::CREATED)
            ->exists();
    }

    /** 文字列のIDを、移行の後の形に読み替える(旧い連番で移行済みなら uuid5。それ以外はそのまま)。 */
    public static function resolve(string $id): string
    {
        return self::isLegacyNumber($id) && self::isMigrated($id) ? self::uuid5($id) : $id;
    }
}
