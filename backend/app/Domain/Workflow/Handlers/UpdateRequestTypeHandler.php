<?php

namespace App\Domain\Workflow\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Workflow\Aggregates\RequestTypeAggregate;
use App\Domain\Workflow\Commands\UpdateRequestType;
use App\Models\RequestType;

/**
 * 申請種別を更新する(無効化・有効化を含む)。省略された項目は集約の現在値を使い、イベントには全項目を書く。
 * `code` の変更は集約が拒否する。
 *
 * @implements CommandHandler<UpdateRequestType>
 */
class UpdateRequestTypeHandler implements CommandHandler
{
    public function handle(Command $command): RequestType
    {
        assert($command instanceof UpdateRequestType);

        RequestTypeAggregate::retrieve($command->requestTypeId)
            ->recordUpdated($command->code, $command->changes)
            ->persist();

        return RequestType::query()->findOrFail($command->requestTypeId);
    }
}
