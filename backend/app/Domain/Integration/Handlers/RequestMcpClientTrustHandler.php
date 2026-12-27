<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\McpClientTrustAggregate;
use App\Domain\Integration\Commands\RequestMcpClientTrust;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Models\McpTrustRequestLink;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * UC-I005: 一般社員が管理者に認定を依頼する。提出の前に、依頼の可否を判定する(docs/changesets/20261220-trusted-mcp-clients 決定5)。
 * - 既に認定済みなら拒否(集約の検査)。
 * - 依頼者が`mcp_client.trust`(全社)を持つなら拒否(直接認定できる)。
 * - 承認者が`mcp_client.trust`を持たないなら拒否(項目`approver_user_id`)。
 * - 同一クライアント・同一依頼者の依頼が下書き・承認待ちとして残っていれば拒否(重複)。
 * 申請の作成は、イベントを受けるワークフロー側のReactorが行う。
 *
 * @implements CommandHandler<RequestMcpClientTrust>
 */
class RequestMcpClientTrustHandler implements CommandHandler
{
    public function __construct(private readonly EffectiveAccessResolver $access) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof RequestMcpClientTrust);

        $requester = User::query()->findOrFail($command->requesterUserId);
        if ($this->access->hasGlobalPermission($requester, McpClientTrustPolicy::PERMISSION)) {
            throw new DomainRuleException('管理権限(mcp_client.trust)を持つ方は、依頼せずにこのアプリを認定できます。');
        }

        $approver = User::query()->find($command->approverUserId);
        if ($approver === null || ! $this->access->hasGlobalPermission($approver, McpClientTrustPolicy::PERMISSION)) {
            throw ValidationException::withMessages(['approver_user_id' => ['指定した承認者にはアプリの認定を承認する権限がありません。承認者を選び直してください。']]);
        }

        if (McpTrustRequestLink::query()->open()->where('client_id', $command->clientId)->where('requester_user_id', $requester->id)->exists()) {
            throw new DomainRuleException('このアプリの利用は既に管理者へ依頼中です。');
        }

        McpClientTrustAggregate::retrieve($command->clientId)
            ->requestTrust(
                clientName: $command->clientName,
                redirectHost: $command->redirectHost,
                requesterUserId: $requester->id,
                approverUserId: $approver->id,
                purpose: $command->purpose,
                redirectUris: $command->redirectUris,
            )
            ->persist();

        return $command->clientId;
    }
}
