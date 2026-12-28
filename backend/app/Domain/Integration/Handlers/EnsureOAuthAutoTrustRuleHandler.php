<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthAutoTrustRuleAggregate;
use App\Domain\Integration\Commands\EnsureOAuthAutoTrustRule;
use App\Domain\Integration\Services\AggregateWriter;
use App\Domain\Integration\Support\OAuthRedirectUrl;

/**
 * 新しいリダイレクトURLの未信頼のルールを自動作成する(システム。権限は要らない)。URLが規則に合わなければルールを作らない。
 * すでにあれば何もしない(冪等)。同時の要求の版の衝突は`AggregateWriter`が再取得して、「ある」を見て何もしない。
 *
 * @implements CommandHandler<EnsureOAuthAutoTrustRule>
 */
class EnsureOAuthAutoTrustRuleHandler implements CommandHandler
{
    public function __construct(private readonly AggregateWriter $writer) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof EnsureOAuthAutoTrustRule);

        $normalized = OAuthRedirectUrl::normalize($command->redirectUrl);
        if ($normalized === null) {
            return null;
        }
        $ruleId = OAuthRedirectUrl::ruleId($normalized);

        $this->writer->apply(
            OAuthAutoTrustRuleAggregate::class,
            $ruleId,
            fn (OAuthAutoTrustRuleAggregate $aggregate) => $aggregate->registerIfAbsent($normalized, $command->label, $command->firstClientId),
        );

        return $ruleId;
    }
}
