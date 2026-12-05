<?php

namespace App\Domain\SpecialLeave\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 特別休暇を申請する(特別休暇申請の集約を作る)。
 *
 * requestIdは集約ID(=申請ID)で、呼び出し側(コントローラ/Reactor)が生成して渡す。
 * workflowRequestIdは申請・承認文脈のワークフローと対応する場合に指定する(指定時は申請を
 * `special_leave.request_shared`として記録し、ワークフローの提出はWorkflow側のReactorが行う)。
 * approverUserIdがnullなら申請者本人(承認不要の設定での直接の申請)。直接の申請(viaReactor=false)は承認が必要な設定なら
 * 拒否され、承認不要の設定なら申請の記録の後に承認(approvedByUserId=null)まで記録する。
 * viaReactor=true(workflow_request.drafted からのReactor発行)のとき、同じ申請IDが既に申請済みなら何もしない(冪等)。
 */
class RequestSpecialLeave implements Command
{
    public function __construct(
        public readonly string $userId,
        public readonly string $specialLeaveTypeId,
        /** @var list<string> 申請する日(Y-m-d、1日以上。期間・複数日は全日のみ) */
        public readonly array $dates,
        public readonly string $leaveType,
        public readonly ?float $hours,
        public readonly ?string $approverUserId,
        public readonly ?string $reason,
        public readonly ?string $workflowRequestId = null,
        public readonly ?string $requestId = null,
        public readonly ?string $requestGroupId = null,
        public readonly bool $viaReactor = false,
        public readonly ?string $initiatedByUserId = null,
    ) {}
}
