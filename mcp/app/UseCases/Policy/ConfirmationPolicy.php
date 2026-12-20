<?php

namespace App\UseCases\Policy;

use InvalidArgumentException;

/**
 * 確認フロー(AI推定値を利用者が確認してから確定させるか)の方針(mcp/の設定)。backendの仕様ではない。
 * 値は config/mcp.php の confirmation.<操作名>(環境変数で切り替え)。
 *
 * - draft_confirm(既定): 未確認のAI推定値の重要項目が残っていれば拒否する。
 * - direct: 未確認チェックを行わない(ready_to_submit等の状態チェックは別に行う)。
 */
class ConfirmationPolicy
{
    public const DRAFT_CONFIRM = 'draft_confirm';

    public const DIRECT = 'direct';

    public function requiresConfirmedAiFields(string $operation): bool
    {
        $mode = config("mcp.confirmation.{$operation}", self::DRAFT_CONFIRM);

        return match ($mode) {
            self::DRAFT_CONFIRM => true,
            self::DIRECT => false,
            default => throw new InvalidArgumentException(
                "mcp.confirmation.{$operation} の値が不正です(draft_confirm または direct): ".var_export($mode, true)
            ),
        };
    }
}
