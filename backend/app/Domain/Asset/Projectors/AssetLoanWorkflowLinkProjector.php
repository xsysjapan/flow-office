<?php

namespace App\Domain\Asset\Projectors;

use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Models\AssetLoanWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * ワークフローID→備品の貸出申請の対応表(asset_loan_workflow_links)を作る。
 *
 * - workflow_request.drafted: requestTypeCodeが asset_loan で form_data.asset_id が null でないときだけ、
 *   集約ID(=ワークフローID)・資産ID・申請者・用途を対応付ける。資産IDが無い下書きは対応を作らない
 *   (提出のときに何もしない今の挙動を保つ)。
 *
 * workflow_request_idをキーにupsertする(冪等)。再生成は対応表を空にしてから作り直す(ReadModelRebuilder)。
 */
class AssetLoanWorkflowLinkProjector extends Projector
{
    private const REQUEST_TYPE_CODE = 'asset_loan';

    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->requestTypeCode !== self::REQUEST_TYPE_CODE) {
            return;
        }

        $assetId = $event->formData['asset_id'] ?? null;
        if ($assetId === null) {
            return;
        }

        AssetLoanWorkflowLink::query()->updateOrCreate(
            ['workflow_request_id' => $event->aggregateRootUuid()],
            [
                'asset_id' => $assetId,
                'applicant_user_id' => $event->applicantUserId,
                'purpose' => $event->formData['purpose'] ?? null,
            ],
        );
    }
}
