<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\Integration\Support\OAuthClientContext;

/**
 * 管理者がOAuth2クライアントをブロックする(権限`oauth_client.trust`。同じ状態なら何もしない)。信頼とは別の軸。連携の無効化・削除とも別。
 */
class BlockOAuthClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $changedByUserId,
        public readonly OAuthClientContext $context,
        public readonly ?string $note = null,
    ) {}
}
