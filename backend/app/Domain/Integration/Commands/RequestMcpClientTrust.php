<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I005: 一般社員が管理者(承認者)に、MCPクライアントの認定を依頼する(1回の呼び出し=1 Command。原則17)。
 * 入力の`clientId`・`clientName`・`redirectHost`は、署名付きrequest(JWT)を検証した結果だけを入れる。
 * 申請(ワークフロー)の下書きと提出は、イベントを受けるReactorが行う。
 */
class RequestMcpClientTrust implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly string $redirectHost,
        public readonly string $requesterUserId,
        public readonly string $approverUserId,
        public readonly string $purpose,
        /** 依頼時点のredirect URI(署名のredirect_uris)。承認の時点で接続先を認定するために依頼に持つ。 @var array<int, string>|null */
        public readonly ?array $redirectUris = null,
    ) {}
}
