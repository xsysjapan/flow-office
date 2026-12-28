<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 管理者がOAuth2クライアントの名前・redirect URIを変更する(種別・シークレットは変えられない)。
 */
class UpdateOAuthClient implements Command
{
    /**
     * @param  array<int, string>  $redirectUris
     */
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly array $redirectUris,
        public readonly string $updatedByUserId,
    ) {}
}
