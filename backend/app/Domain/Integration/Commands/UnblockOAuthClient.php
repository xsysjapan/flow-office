<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\Integration\Support\OAuthClientContext;

/**
 * 管理者がOAuth2クライアントのブロックを解除する(権限`oauth_client.trust`。同じ状態なら何もしない)。
 */
class UnblockOAuthClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $changedByUserId,
        public readonly OAuthClientContext $context,
        public readonly ?string $note = null,
    ) {}
}
