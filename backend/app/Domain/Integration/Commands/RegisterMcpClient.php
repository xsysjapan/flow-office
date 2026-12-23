<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 管理者がOAuth2クライアントを登録する(docs/changesets/20261224-admin-oauth-client-management)。
 * `certify`が真なら登録と同時に組織として認定する(認定には`mcp_client.trust`も必要)。
 * シークレットは入力にも永続の項目にも含めない(Handlerの結果としてだけ返す)。
 */
class RegisterMcpClient implements Command
{
    /**
     * @param  array<int, string>  $redirectUris
     */
    public function __construct(
        public readonly string $clientName,
        public readonly array $redirectUris,
        public readonly bool $isConfidential,
        public readonly bool $certify,
        public readonly string $registeredByUserId,
    ) {}
}
