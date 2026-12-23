<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\ApplicationIntegrationAggregate;
use App\Domain\Integration\Commands\ChangeIntegrationScopes;
use App\Domain\Integration\Services\IntegrationScopeChangePolicy;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * 連携の許可する操作(スコープ)を変更する(docs/changesets/20261220-integration-scope-edit 決定2・11)。
 *
 * 再発行はしない(トークン文字列を変えないため、mcpの保存トークンが無効にならない)。無効化中の連携は拒否する(changeset 20261224)。集約に記録し、
 * 同じトランザクションでトークンのabilitiesを列挙値で検証済みのスコープへ更新する。差分が無いときは何もしない(冪等)。
 *
 * @implements CommandHandler<ChangeIntegrationScopes>
 */
class ChangeIntegrationScopesHandler implements CommandHandler
{
    public function __construct(private readonly IntegrationScopeChangePolicy $policy) {}

    public function handle(Command $command): ApplicationIntegration
    {
        assert($command instanceof ChangeIntegrationScopes);

        $integration = ApplicationIntegration::query()->findOrFail($command->integrationId);
        $aggregate = ApplicationIntegrationAggregate::retrieve($integration->id);

        // 無効化中の連携は変更できない(画面では出さない。APIでも防ぐ。changeset 20261224 決定4・2)。
        if ($aggregate->status() === 'disabled') {
            throw new DomainRuleException('無効化中の連携は許可する操作を変更できません。有効化してから変更してください。');
        }

        // 「自分は誰か」の確認に必要なprofile:self:readは、欠落していても常に含める。
        $requested = array_values(array_unique([IntegrationScopeType::PROFILE_SELF_READ, ...$command->scopes]));
        $previous = $aggregate->scopes();

        $this->policy->assertActorMayChange($previous, $requested, $aggregate->ownerUserId() === $command->changedByUserId);

        $owner = $aggregate->ownerUserId() === null ? null : User::query()->find($aggregate->ownerUserId());
        $violations = $this->policy->violations($aggregate, $owner, $requested);
        if ($violations !== []) {
            throw ValidationException::withMessages(['scopes' => $violations]);
        }

        if (! $this->differs($previous, $requested)) {
            return $this->load($integration->id);
        }

        // トークンが無い(失効・再発行の直後)なら、何も記録せず拒否する。
        $token = $integration->personalAccessToken;
        if ($token === null) {
            throw ValidationException::withMessages(['scopes' => ['連携のアクセストークンが無いため変更できません。再発行してください。']]);
        }

        $aggregate->changeScopes($requested, $command->changedByUserId, $command->operationRoute)->persist();

        $token->forceFill(['abilities' => $requested])->save();

        return $this->load($integration->id);
    }

    /**
     * @param  array<int, string>  $previous
     * @param  array<int, string>  $requested
     */
    private function differs(array $previous, array $requested): bool
    {
        return array_diff($requested, $previous) !== [] || array_diff($previous, $requested) !== [];
    }

    private function load(string $integrationId): ApplicationIntegration
    {
        return ApplicationIntegration::query()->with(['scopes', 'personalAccessToken'])->findOrFail($integrationId);
    }
}
