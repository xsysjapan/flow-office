<?php

namespace App\Domain\EventSourcing\Repositories;

use App\Support\OperationContextHolder;
use Spatie\EventSourcing\StoredEvents\Repositories\EloquentStoredEventRepository;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Spatie\EventSourcing\StoredEvents\StoredEvent;

/**
 * 保存する全イベントのmeta_dataへ、現在の操作の文脈(操作経路)を合成する。
 * persistMany()は内部でpersist()を呼ぶため、ここ1か所で全イベントに効く。
 * イベントが既に持つキー(history-normalization・created-at等)は上書きしない。
 */
class OperationContextStoredEventRepository extends EloquentStoredEventRepository
{
    public function __construct(private readonly OperationContextHolder $holder)
    {
        parent::__construct();
    }

    public function persist(ShouldBeStored $event, ?string $uuid = null): StoredEvent
    {
        $event->setMetaData($event->metaData() + $this->holder->current()->toMetaData());

        return parent::persist($event, $uuid);
    }
}
