<?php

namespace App\Domain\Workflow\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

class WorkflowRequestSubmitted extends ShouldBeStored
{
    public function __construct(
        public readonly string $submittedByUserId,
        // 承認不要の提出ではnull。過去のイベントは値を持つ。
        public readonly ?string $approverUserId = null,
    ) {}
}
