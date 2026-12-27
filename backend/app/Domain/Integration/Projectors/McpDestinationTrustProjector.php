<?php

namespace App\Domain\Integration\Projectors;

use App\Domain\Integration\Events\McpDestinationRefreshPolicyChanged;
use App\Domain\Integration\Events\McpDestinationTrusted;
use App\Domain\Integration\Events\McpDestinationUntrusted;
use App\Models\McpTrustedDestination;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * mcp_destination.trusted / untrusted / refresh_policy_changed から`mcp_trusted_destinations`(認定した接続先の一覧)を作る。
 * 行のキーは接続先のキー(destination_id)。`trusted_at`はイベントの発生日時(再生しても同じ値になる)。
 * 解除は行を消す。更新の扱いの変更は行の列だけを変える(行が無ければ何もしない。順序非依存)。
 */
class McpDestinationTrustProjector extends Projector
{
    public function onMcpDestinationTrusted(McpDestinationTrusted $event): void
    {
        McpTrustedDestination::query()->updateOrCreate(
            ['destination_id' => $event->destinationId],
            [
                'redirect_uri' => $event->redirectUri,
                'label' => $event->label,
                'refresh_token_policy' => $event->refreshTokenPolicy,
                'trusted_by_user_id' => $event->trustedByUserId,
                'trusted_by_user_name' => $event->trustedByUserName,
                'trusted_at' => $event->createdAt(),
            ],
        );
    }

    public function onMcpDestinationUntrusted(McpDestinationUntrusted $event): void
    {
        McpTrustedDestination::query()->whereKey($event->destinationId)->delete();
    }

    public function onMcpDestinationRefreshPolicyChanged(McpDestinationRefreshPolicyChanged $event): void
    {
        McpTrustedDestination::query()
            ->whereKey($event->destinationId)
            ->update(['refresh_token_policy' => $event->refreshTokenPolicy]);
    }
}
