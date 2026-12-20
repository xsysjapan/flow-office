<?php

namespace App\UseCases\Policy;

use InvalidArgumentException;

/**
 * 確認フロー(AI推定値を利用者が確認してから確定させるか)の方針(mcp/の設定)。backendの仕様ではない。
 * 値は config/mcp.php の confirmation.<操作名>(環境変数で切り替え)。
 *
 * - direct(既定): 未確認チェックを行わない(ready_to_submit等の状態チェックは別に行う)。AI推定値は即時に反映してよい
 *   (CLAUDE.md 原則11。入力元は監査ログで確認する)。
 * - draft_confirm: 未確認のAI推定値の重要項目が残っていれば拒否する(環境変数で戻せる運用の選択肢)。
 */
class ConfirmationPolicy
{
    public const DRAFT_CONFIRM = 'draft_confirm';

    public const DIRECT = 'direct';

    public function requiresConfirmedAiFields(string $operation): bool
    {
        $mode = config("mcp.confirmation.{$operation}", self::DIRECT);

        return match ($mode) {
            self::DRAFT_CONFIRM => true,
            self::DIRECT => false,
            default => throw new InvalidArgumentException(
                "mcp.confirmation.{$operation} の値が不正です(draft_confirm または direct): ".var_export($mode, true)
            ),
        };
    }
}
