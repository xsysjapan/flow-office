<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\Integration\Support\OAuthClientContext;

/**
 * DCRのOAuth2クライアントを、backendが初めて知ったときに記録する(未記録のときだけ。冪等)。初期状態は記録時点の自動信頼ルールの評価結果。
 * 同期Reactor`RecordOAuthClientOnIntegrationRegistered`が、連携の許可(`application_integration.registered`)を受けて発行する。
 */
class RecordOAuthClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly OAuthClientContext $context,
    ) {}
}
