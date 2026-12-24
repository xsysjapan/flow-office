<?php

namespace App\Domain\Leave\Exceptions;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;

/**
 * 承認が必要な会社で、休暇を直接申請(承認者を指定せず、承認なしで申請する入口)しようとしたときの拒否。
 * APIでは既存の`message`に加えて`error_code`(`approval_required`)を返す(bootstrap/app.php)。
 * MCPは文言ではなくこのコードで「承認者を指定して申請し直す」を判断する(変更セット 20261224-mcp-leave-requests 決定3)。
 */
class LeaveApprovalRequiredException extends DomainRuleException
{
    public const ERROR_CODE = 'approval_required';
}
