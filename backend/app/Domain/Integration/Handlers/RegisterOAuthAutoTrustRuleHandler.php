<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthAutoTrustRuleAggregate;
use App\Domain\Integration\Commands\RegisterOAuthAutoTrustRule;
use App\Domain\Integration\Services\AggregateWriter;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Domain\Integration\Support\OAuthRedirectUrl;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * 自動信頼ルールを登録する。権限(`oauth_client.trust`)は本人の全社の権限で判定する。URLは検証して正規化し、キー(rule_id)を決めてから記録する。
 * すでにあるURL(自動作成を含む)は422(項目`redirect_url`。一覧で初期設定を変えてもらう)。
 *
 * 戻り値は登録したルールのキー(rule_id)。
 *
 * @implements CommandHandler<RegisterOAuthAutoTrustRule>
 */
class RegisterOAuthAutoTrustRuleHandler implements CommandHandler
{
    public function __construct(
        private readonly EffectiveAccessResolver $access,
        private readonly AggregateWriter $writer,
    ) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof RegisterOAuthAutoTrustRule);

        $actor = User::query()->findOrFail($command->createdByUserId);
        if (! $this->access->hasGlobalPermission($actor, ApplicationClientTrustPolicy::PERMISSION)) {
            throw new AuthorizationException('自動信頼ルールを登録するには、管理権限が必要です。');
        }

        $normalized = OAuthRedirectUrl::normalize($command->redirectUrl);
        if ($normalized === null) {
            throw ValidationException::withMessages(['redirect_url' => [OAuthRedirectUrl::problem($command->redirectUrl) ?? 'リダイレクトURLが不正です。']]);
        }
        $ruleId = OAuthRedirectUrl::ruleId($normalized);

        $this->writer->apply(OAuthAutoTrustRuleAggregate::class, $ruleId, function (OAuthAutoTrustRuleAggregate $aggregate) use ($command, $normalized, $actor) {
            if ($aggregate->exists()) {
                throw ValidationException::withMessages(['redirect_url' => ['このリダイレクトURLの自動信頼ルールは既にあります。一覧で初期設定を変えてください。']]);
            }

            $aggregate->register($normalized, $command->label, $command->initialTrusted, $command->initialRefreshTokenPolicy, $actor->id, (string) $actor->name);
        });

        return $ruleId;
    }
}
