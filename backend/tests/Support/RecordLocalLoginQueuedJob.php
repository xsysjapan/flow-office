<?php

namespace Tests\Support;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\UserManagement\Commands\RecordLocalLogin;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * 文脈がキュー・ジョブ内で system になることを確かめるためのテスト用ジョブ(DBキュー経由で実行する)。
 */
class RecordLocalLoginQueuedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly string $userId) {}

    public function handle(CommandBus $commandBus): void
    {
        $commandBus->dispatch(new RecordLocalLogin(userId: $this->userId));
    }
}
