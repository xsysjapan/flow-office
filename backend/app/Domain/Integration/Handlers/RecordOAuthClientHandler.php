<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Commands\RecordOAuthClient;
use App\Domain\Integration\Services\OAuthClientStateWriter;

/**
 * DCRのOAuth2クライアントを初めて記録する。記録済みなら何もしない(冪等)。同時の要求の版の衝突は`AggregateWriter`が再取得して、
 * 「記録済み」を見て何もしない(docs/changesets/20261227-oauth-client-trust 仕様確定事項A.3)。
 * 初期状態は記録時点の自動信頼ルールの評価結果(`AutoTrustRulePolicy`)。削除済みのクライアントは DomainRuleException(許可を422にする)。
 *
 * @implements CommandHandler<RecordOAuthClient>
 */
class RecordOAuthClientHandler implements CommandHandler
{
    public function __construct(private readonly OAuthClientStateWriter $writer) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof RecordOAuthClient);

        $this->writer->apply($command->clientId, $command->context, fn () => null);

        return $command->clientId;
    }
}
