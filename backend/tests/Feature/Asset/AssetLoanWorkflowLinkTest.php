<?php

namespace Tests\Feature\Asset;

use App\Domain\Asset\Commands\RegisterAsset;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Models\Asset;
use App\Models\AssetLendingMethod;
use App\Models\AssetLoanRequest;
use App\Models\AssetLoanWorkflowLink;
use App\Models\AssetManagementType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesRequestTypes;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 備品の貸出申請の対応表(asset_loan_workflow_links)と、提出のReactorの読み替え(spec 論点1・論点2)。
 * 提出のときに workflow_requests・request_types を読まず、対応表(と提出イベント)だけで貸出申請の行を作る。
 */
class AssetLoanWorkflowLinkTest extends TestCase
{
    use GrantsApprovalPermission;
    use CreatesRequestTypes;
    use RefreshDatabase;

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }

    private function ensureAssetLoanType(): void
    {
        $this->createRequestTypeIfMissing(['code' => 'asset_loan'] + [
            'name' => '備品貸出申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);
    }

    private function registerApprovalAsset(User $backoffice): Asset
    {
        return $this->bus()->dispatch(new RegisterAsset(
            assetNo: 'EQ-'.uniqid(),
            name: 'タブレット',
            category: 'PC',
            serialNumber: null,
            managementType: AssetManagementType::LENDING,
            lendingMethod: AssetLendingMethod::APPROVAL,
            defaultLocationText: null,
            notes: null,
            registeredByUserId: $backoffice->id,
        ));
    }

    public function test_drafting_an_asset_loan_with_an_asset_records_the_link_with_the_asset_applicant_and_purpose(): void
    {
        $this->ensureAssetLoanType();
        $applicant = User::factory()->create();
        $asset = $this->registerApprovalAsset(User::factory()->create());

        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'asset_loan',
            applicantUserId: $applicant->id,
            title: 'タブレット貸出申請',
            formData: ['asset_id' => $asset->id, 'purpose' => 'リモート会議用'],
        ));

        $link = AssetLoanWorkflowLink::query()->findOrFail($draft->id);
        $this->assertSame($asset->id, $link->asset_id);
        $this->assertSame($applicant->id, $link->applicant_user_id);
        $this->assertSame('リモート会議用', $link->purpose);
    }

    public function test_a_draft_without_an_asset_id_records_no_link_and_submitting_creates_no_loan_request(): void
    {
        $this->ensureAssetLoanType();
        $applicant = User::factory()->create();
        $approver = $this->createApprover();

        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'asset_loan',
            applicantUserId: $applicant->id,
            title: '資産未指定',
            formData: ['purpose' => '未指定'],
        ));
        $this->assertFalse(AssetLoanWorkflowLink::query()->whereKey($draft->id)->exists());

        $this->bus()->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $draft->id,
            submittedByUserId: $applicant->id,
            approverUserId: $approver->id,
        ));

        $this->assertFalse(AssetLoanRequest::query()->whereKey($draft->id)->exists());
    }

    public function test_a_draft_of_another_request_type_with_an_asset_id_records_no_link(): void
    {
        $applicant = User::factory()->create();
        $this->createRequestType([
            'code' => 'general_request', 'name' => '一般申請', 'form_schema' => [], 'requires_backoffice_task' => false, 'is_active' => true,
        ]);
        $asset = $this->registerApprovalAsset(User::factory()->create());

        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'general_request',
            applicantUserId: $applicant->id,
            title: '一般',
            formData: ['asset_id' => $asset->id],
        ));

        $this->assertFalse(AssetLoanWorkflowLink::query()->whereKey($draft->id)->exists());
    }

    public function test_submitting_creates_the_loan_request_from_the_link_and_the_submission(): void
    {
        $this->ensureAssetLoanType();
        $applicant = User::factory()->create();
        $approver = $this->createApprover();
        $asset = $this->registerApprovalAsset(User::factory()->create());

        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'asset_loan',
            applicantUserId: $applicant->id,
            title: 'タブレット貸出申請',
            formData: ['asset_id' => $asset->id, 'purpose' => 'リモート会議用'],
            approverUserId: $approver->id,
        ));
        $this->bus()->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $draft->id,
            submittedByUserId: $applicant->id,
            approverUserId: $approver->id,
        ));

        $loan = AssetLoanRequest::query()->findOrFail($draft->id);
        $this->assertSame($asset->id, $loan->asset_id);
        $this->assertSame($applicant->id, $loan->applicant_user_id);
        $this->assertSame($approver->id, $loan->approver_user_id);
        $this->assertSame('リモート会議用', $loan->purpose);
        $this->assertNotNull($loan->submitted_at);
    }
}
