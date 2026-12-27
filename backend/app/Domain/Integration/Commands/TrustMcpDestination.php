<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I005(接続先): 管理者が接続先(リダイレクトURI)を組織として認定する(冪等。認定済みなら何もしない・設定は上書きしない)。
 * `redirectUri`は入力のまま渡す(前後の空白・大文字は正規化されるが、検証はHandlerで行う)。
 *
 * `viaReactor=true`は、クライアントの認定(`mcp_client.trusted`)をReactorが受けて発行する場合に使う。
 * その場合は`mcp_client.trust`を要求しない(連鎖の起点で既に認定の権限を確かめている)。
 */
class TrustMcpDestination implements Command
{
    public function __construct(
        public readonly string $redirectUri,
        public readonly string $label,
        public readonly string $refreshTokenPolicy,
        public readonly string $trustedByUserId,
        public readonly bool $viaReactor = false,
    ) {}
}
