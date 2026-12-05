<?php

namespace App\Domain\Device\Handlers;

use App\Domain\Device\Commands\WarnStaleDevices;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Notification\NotificationRecipients;
use App\Jobs\SendNotificationJob;
use App\Models\Device;
use App\Models\DeviceStatus;
use App\Models\Role;
use Illuminate\Database\Eloquent\Collection;

/**
 * docs/23-usecases-devices.md「端末管理画面」の「最終通信確認」: 一定時間ハートビートが
 * 無い有効な端末をADMINロールの各ユーザーへメールで警告する。cronから毎日実行する想定。
 *
 * @implements CommandHandler<WarnStaleDevices>
 */
class WarnStaleDevicesHandler implements CommandHandler
{
    /**
     * @return Collection<int, Device> 警告対象の端末一覧
     */
    public function handle(Command $command): Collection
    {
        assert($command instanceof WarnStaleDevices);

        // 疎通確認の行が無い(一度も通信なし)か、最終通信が基準より前の端末。最終通信は device_heartbeats を見る。
        $staleDevices = Device::query()
            ->where('status', DeviceStatus::ACTIVE)
            ->where(function ($query) use ($command) {
                $query->whereDoesntHave('heartbeat', fn ($heartbeat) => $heartbeat->whereNotNull('last_seen_at'))
                    ->orWhereHas('heartbeat', fn ($heartbeat) => $heartbeat->where('last_seen_at', '<', now()->subHours($command->staleAfterHours)));
            })
            ->with('heartbeat')
            ->get();

        if ($staleDevices->isEmpty()) {
            return $staleDevices;
        }

        $names = $staleDevices->pluck('name')->implode('、');
        $summary = "{$staleDevices->count()}件の端末が{$command->staleAfterHours}時間以上疎通していません: {$names}";

        foreach (NotificationRecipients::byRoles([Role::ADMIN]) as $recipient) {
            SendNotificationJob::enqueue(
                recipient: $recipient,
                title: '端末の疎通が途絶えています',
                summary: $summary,
                detailUrl: null,
            );
        }

        return $staleDevices;
    }
}
