<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I005: 管理者がMCPクライアントを組織として認定する(冪等。認定済みなら何もしない)。
 * 入力の`clientId`・`clientName`・`redirectHost`は、署名付きrequest(JWT)を検証した結果だけを入れる。
 *
 * `viaReactor=true`は、認定の依頼の承認(`workflow_request.approved`)をReactorが受けて発行する場合に使う。
 * 操作主体は連鎖の起点の操作者(`initiatedByUserId`=承認者)。認定済みなら何もしない(冪等)。
 */
class TrustMcpClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly string $redirectHost,
        public readonly string $trustedByUserId,
        public readonly bool $viaReactor = false,
        public readonly ?string $initiatedByUserId = null,
        /** 認定するクライアントのredirect URI(署名のredirect_uris)。接続先の認定の元。nullは記録なし(旧い依頼・旧い連携)。 @var array<int, string>|null */
        public readonly ?array $redirectUris = null,
    ) {}
}
