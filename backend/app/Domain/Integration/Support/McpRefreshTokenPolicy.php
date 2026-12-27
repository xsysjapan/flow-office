<?php

namespace App\Domain\Integration\Support;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;

/**
 * 接続先のリフレッシュトークンの扱い(docs/changesets/20261227-trusted-destination 決定2)。
 *
 * - `rotate`: 更新のたびに新しいリフレッシュトークンへ入れ替える(既定。規格どおり)。
 * - `reuse`: 入れ替えない(規格から外れる例外。ユーザーが承知した設定。接続先ごとに管理者が設定する)。
 */
final class McpRefreshTokenPolicy
{
    public const ROTATE = 'rotate';

    public const REUSE = 'reuse';

    /** @return array<int, string> */
    public static function values(): array
    {
        return [self::ROTATE, self::REUSE];
    }

    /**
     * @throws DomainRuleException 許可されていない値
     */
    public static function assertValid(string $policy): void
    {
        if (! in_array($policy, self::values(), true)) {
            throw new DomainRuleException('リフレッシュトークンの扱いは rotate か reuse を指定してください。');
        }
    }
}
