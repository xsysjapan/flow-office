<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\McpDestinationTrustAggregate;
use App\Domain\Integration\Commands\TrustMcpDestination;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Domain\Integration\Support\McpDestinationUri;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * 接続先(リダイレクトURI)を組織として認定する。権限(`mcp_client.trust`)は本人の全社の権限で判定する
 * (`viaReactor`のときは判定しない)。URLは検証して正規化し、キー(destination_id)を決めてから記録する。
 * 認定済みなら何もしない(冪等。設定は上書きしない)。
 *
 * 戻り値は`['destination_id' => string, 'created' => bool]`(`created`は今回新しく認定したか)。
 *
 * @implements CommandHandler<TrustMcpDestination>
 */
class TrustMcpDestinationHandler implements CommandHandler
{
    public function __construct(private readonly EffectiveAccessResolver $access) {}

    /**
     * @return array{destination_id: string, created: bool}
     */
    public function handle(Command $command): mixed
    {
        assert($command instanceof TrustMcpDestination);

        $actor = User::query()->findOrFail($command->trustedByUserId);
        if (! $command->viaReactor && ! $this->access->hasGlobalPermission($actor, McpClientTrustPolicy::PERMISSION)) {
            throw new AuthorizationException('接続先を認定するには、管理権限が必要です。');
        }

        $normalized = McpDestinationUri::normalize($command->redirectUri);
        if ($normalized === null) {
            throw ValidationException::withMessages(['redirect_uri' => [McpDestinationUri::problem($command->redirectUri) ?? 'redirect URIが不正です。']]);
        }
        $destinationId = McpDestinationUri::destinationId($normalized);

        $aggregate = McpDestinationTrustAggregate::retrieve($destinationId);
        $created = ! $aggregate->isTrusted();

        $aggregate
            ->trust($normalized, $command->label, $command->refreshTokenPolicy, $actor->id, (string) $actor->name)
            ->persist();

        return ['destination_id' => $destinationId, 'created' => $created];
    }
}
