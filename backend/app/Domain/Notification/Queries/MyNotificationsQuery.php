<?php

namespace App\Domain\Notification\Queries;

use App\Models\Notification;
use App\Models\User;

/**
 * 本人の通知の読み取り(最新の件数・未確認件数)。overview の notifications ブロックが使う。
 * 読み取り専用。既読(confirmed_at)にはしない。GET /notifications/mine の一覧とは別の、件数の固定の要約。
 */
final class MyNotificationsQuery
{
    /**
     * @return array{items: list<array<string, mixed>>, unread_count: int}
     */
    public function latest(User $user, int $limit = 10): array
    {
        $items = Notification::query()
            ->where('recipient_user_id', $user->id)
            ->latest('queued_at')
            ->limit($limit)
            ->get()
            ->map(fn (Notification $notification) => [
                'id' => $notification->id,
                'title' => $notification->title,
                'summary' => $notification->summary,
                'detail_url' => $notification->detail_url,
                'queued_at' => $notification->queued_at?->toIso8601String(),
                'sent_at' => $notification->sent_at?->toIso8601String(),
                'confirmed_at' => $notification->confirmed_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $unread = Notification::query()
            ->where('recipient_user_id', $user->id)
            ->whereNull('confirmed_at')
            ->count();

        return ['items' => $items, 'unread_count' => $unread];
    }
}
