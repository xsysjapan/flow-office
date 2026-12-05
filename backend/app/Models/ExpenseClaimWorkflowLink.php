<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * ワークフローID→経費精算の対応(expense_claim_workflow_links)。
 * 派生データで、ExpenseClaimWorkflowLinkProjector だけが書き込む。主キーはワークフローのUUID
 * (イベントの集約IDをそのまま使い、DB採番しない)。
 */
#[Fillable(['workflow_request_id', 'claim_id', 'stored_event_id'])]
class ExpenseClaimWorkflowLink extends Model
{
    protected $primaryKey = 'workflow_request_id';

    public $incrementing = false;

    protected $keyType = 'string';
}
