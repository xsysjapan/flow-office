<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 管理者が自動信頼ルール(リダイレクトURL(完全一致)の初期設定)を登録する(権限`oauth_client.trust`)。すでにあるURL(自動作成を含む)は422。
 * `redirectUrl`は入力のまま渡す(前後の空白・大文字は正規化されるが、検証はHandlerで行う)。
 */
class RegisterOAuthAutoTrustRule implements Command
{
    public function __construct(
        public readonly string $redirectUrl,
        public readonly string $label,
        public readonly bool $initialTrusted,
        public readonly string $initialRefreshTokenPolicy,
        public readonly string $createdByUserId,
    ) {}
}
