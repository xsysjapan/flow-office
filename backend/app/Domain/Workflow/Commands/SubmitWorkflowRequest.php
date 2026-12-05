<?php

namespace App\Domain\Workflow\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-W002: 社員が申請する(申請)。承認者は都度指定できる。
 *
 * `viaReactor=true`は、休暇申請の提出(`.shared`)などをReactorが連鎖させる場合に使う。
 * 申請者本人のチェックは行わず、下書き(DRAFT)以外(提出済み等)の状態なら何もしない(冪等)。
 * 記録する提出者IDは`initiatedByUserId`(連鎖の起点となった操作者ID)を使う。
 *
 * `autoApproval=true`は、業務側が承認不要設定(承認ルート無しで提出と同時に承認済み)と判定して
 * 発行した提出であることを表す。`viaReactor=true`のときだけ意味を持ち、承認者に提出者本人を
 * 指定していても承認権限(approval.execute)の判定を省く。API経由の呼び出しでは指定できない。
 */
class SubmitWorkflowRequest implements Command
{
    public function __construct(
        public readonly string $workflowRequestId,
        public readonly string $submittedByUserId,
        public readonly ?string $approverUserId = null,
        public readonly bool $viaReactor = false,
        public readonly ?string $initiatedByUserId = null,
        public readonly bool $autoApproval = false,
    ) {}
}
