<?php

namespace App\Domain\AuthenticationKey\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 無効化した認証キーを有効に戻す。有効化は同じ(key_type, key_hash)の有効な行が無いときだけ行える。
 */
class EnableAuthenticationKey implements Command
{
    public function __construct(
        public readonly string $authenticationKeyId,
        public readonly string $enabledByUserId,
    ) {}
}
