<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * ワークフローID→備品の貸出申請の対応(asset_loan_workflow_links)。
 * 派生データで、AssetLoanWorkflowLinkProjector だけが書き込む。主キーはワークフローのUUID
 * (イベントの集約IDをそのまま使い、DB採番しない)。
 */
#[Fillable(['workflow_request_id', 'asset_id', 'applicant_user_id', 'purpose'])]
class AssetLoanWorkflowLink extends Model
{
    protected $primaryKey = 'workflow_request_id';

    public $incrementing = false;

    protected $keyType = 'string';
}
