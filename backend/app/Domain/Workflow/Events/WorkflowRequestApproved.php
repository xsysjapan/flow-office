<?php

namespace App\Domain\Workflow\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * このイベントを App\Domain\BackOffice\Reactors\CreateBackOfficeTaskOnApprovalReactor が購読し、
 * 必要な申請種別ならバックオフィスタスクを自動生成する (UC-B001)。
 */
class WorkflowRequestApproved extends ShouldBeStored
{
    public function __construct(
        // nullは、経費精算のapproval_skip_threshold等による自動承認を表す。
        public readonly ?string $approvedByUserId,
    ) {}
}
