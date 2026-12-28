<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 新しいリダイレクトURLを初めて認識したとき、未信頼(初期の信頼=未信頼・リフレッシュトークンの更新方式=毎回更新)の自動信頼ルールを自動作成する(システム。権限は要らない)。
 * すでにルールがあれば何もしない(冪等)。同期Reactor`EnsureAutoTrustRulesOnOAuthClientRecorded`が発行する。
 */
class EnsureOAuthAutoTrustRule implements Command
{
    public function __construct(
        public readonly string $redirectUrl,
        public readonly string $label,
        public readonly string $firstClientId,
    ) {}
}
