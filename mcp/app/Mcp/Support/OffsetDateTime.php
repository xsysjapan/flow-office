<?php

namespace App\Mcp\Support;

/**
 * 時刻指定の入力(打刻・訂正の punched_at)の形式。ISO8601で、オフセットを必ず付ける(例: 2026-12-24T09:00:00+09:00)。
 * オフセットの無い時刻は、どのタイムゾーンの時刻か決められないため受け付けない(利用者のタイムゾーンは get_my_profile で確認する)。
 * 日付の妥当性・未来時刻などの業務の判定はbackendが行う。
 */
final class OffsetDateTime
{
    public const PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/';

    public const MESSAGE = '日時は ISO8601 でオフセット付きに指定してください(例: 2026-12-24T09:00:00+09:00)';

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }

    /**
     * Laravelの検証ルール(クロージャ)。パターンに'|'を含むため文字列のルールにはしない。
     *
     * @return \Closure(string, mixed, \Closure): void
     */
    public static function rule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! self::isValid($value)) {
                $fail(self::MESSAGE);
            }
        };
    }
}
