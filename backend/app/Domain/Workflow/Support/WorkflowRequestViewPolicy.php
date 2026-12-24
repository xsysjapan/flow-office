<?php

namespace App\Domain\Workflow\Support;

use App\Models\EntityShare;
use App\Models\User;
use App\Models\WorkflowRequest;

/**
 * 申請詳細(`GET /workflow-requests/{id}`)を閲覧できるかを判定する。
 *
 * - フルアクセス(Web・ability`*`のトークン)で、業務と連携しない申請(subject_type無し): 従来どおり誰でも閲覧できる。
 * - それ以外(業務と連携する申請、またはフルアクセスでないトークン=連携): 申請者・承認者、または
 *   entity_sharesで自分宛に共有されている場合のみ。連携のトークンでは業務と連携しない申請も同じ判定にする
 *   (MCPからの経路で他人の申請を読ませないため。変更セット 20261224-mcp-approvals 決定3)。
 *
 * 判定は呼び出し元(Controller)に書かず、ここで直接テストする。
 */
final class WorkflowRequestViewPolicy
{
    public function canView(WorkflowRequest $workflowRequest, User $user, bool $fullAccess): bool
    {
        if ($fullAccess && $workflowRequest->subject_type === null) {
            return true;
        }

        if ($user->id === $workflowRequest->applicant_user_id || $user->id === $workflowRequest->approver_user_id) {
            return true;
        }

        if ($workflowRequest->subject_type === null) {
            return false;
        }

        return EntityShare::query()
            ->where('shareable_type', $workflowRequest->subject_type)
            ->where('shareable_id', $workflowRequest->subject_id)
            ->where('shared_with_user_id', $user->id)
            ->exists();
    }

    /** 閲覧できなければ403を投げる。 */
    public function authorizeView(WorkflowRequest $workflowRequest, User $user, bool $fullAccess): void
    {
        abort_unless($this->canView($workflowRequest, $user, $fullAccess), 403, 'この申請を閲覧する権限がありません。');
    }
}
