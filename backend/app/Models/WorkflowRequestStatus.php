<?php

namespace App\Models;

/**
 * workflow_requests.status の許容値。
 */
final class WorkflowRequestStatus
{
    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const RETURNED = 'returned';

    public const CANCELLED = 'cancelled';

    /**
     * 却下(最終状態。取消・同じIDでの提出は不可)。再申請は「申請し直す」で新しい申請を作る(前の申請IDは保持する)。
     * 業務と連携した申請も却下できる。業務側は差戻しと同じ結果になる(新しい状態は作らない。
     * changeset 20261224-rejection-final-state)。MCPクライアントの認定の依頼は却下できない。
     */
    public const REJECTED = 'rejected';

    /**
     * 取消可能なステータス (UC-W005)。REJECTEDは終端状態であり、却下という行為自体を
     * 取り消す操作は設けない(ルートCLAUDE.md「絶対に外してはいけない設計原則」13番)ため
     * 含めない。RETURNED(差戻し)も終わりの状態で、取消も提出もできない(再申請は新しい
     * ワークフロー。docs/10 UC-W004)。
     *
     * @return array<int, string>
     */
    public static function cancellable(): array
    {
        return [self::DRAFT, self::SUBMITTED];
    }
}
