<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthAutoTrustRuleAggregate;
use App\Domain\Integration\Commands\DeleteOAuthAutoTrustRule;
use App\Domain\Integration\Services\AggregateWriter;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 自動信頼ルールを削除する。権限(`oauth_client.trust`)は本人の全社の権限で判定する。ルールが無ければ404。
 * すでに記録されたOAuth2クライアントには影響しない。
 *
 * @implements CommandHandler<DeleteOAuthAutoTrustRule>
 */
class DeleteOAuthAutoTrustRuleHandler implements CommandHandler
{
    public function __construct(
        private readonly EffectiveAccessResolver $access,
        private readonly AggregateWriter $writer,
    ) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof DeleteOAuthAutoTrustRule);

        $actor = User::query()->findOrFail($command->deletedByUserId);
        if (! $this->access->hasGlobalPermission($actor, ApplicationClientTrustPolicy::PERMISSION)) {
            throw new AuthorizationException('自動信頼ルールを削除するには、管理権限が必要です。');
        }

        $this->writer->apply(OAuthAutoTrustRuleAggregate::class, $command->ruleId, function (OAuthAutoTrustRuleAggregate $aggregate) use ($actor) {
            if (! $aggregate->exists()) {
                throw new NotFoundHttpException('自動信頼ルールが見つかりません。');
            }

            $aggregate->delete($actor->id, (string) $actor->name);
        });

        return $command->ruleId;
    }
}
