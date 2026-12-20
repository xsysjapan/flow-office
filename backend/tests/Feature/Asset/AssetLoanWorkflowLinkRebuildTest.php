<?php

namespace Tests\Feature\Asset;

use App\Domain\Asset\Commands\RegisterAsset;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Models\AssetLendingMethod;
use App\Models\AssetLoanRequest;
use App\Models\AssetLoanWorkflowLink;
use App\Models\AssetManagementType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\CreatesRequestTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 備品の貸出申請の対応表が、イベントから作り直しても同じになること(spec 論点1・受け入れ条件)。
 * 利用者はイベントで作る(作り直すと消えるため)。
 */
class AssetLoanWorkflowLinkRebuildTest extends TestCase
{
    use CreatesRequestTypes;
    use GrantsApprovalPermission;
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRebuildHeartbeat();
        config(['read_model_rebuild.claim_wait_seconds' => 0]);
        $this->seedAccessControl();
    }

    protected function tearDown(): void
    {
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    public function test_the_link_and_the_loan_request_are_the_same_after_a_read_model_rebuild(): void
    {
        $this->createRequestType([
            'code' => 'asset_loan', 'name' => '備品貸出申請', 'form_schema' => [], 'requires_backoffice_task' => false, 'is_active' => true,
        ]);
        $backoffice = $this->createEventUser('Asset Backoffice');
        $applicant = $this->createEventUser('Asset Applicant');
        $approver = $this->createEventUser('Asset Approver');
        $this->grantApprovalPermission($approver, 'approval_task');

        $bus = app(CommandBus::class);
        $asset = $bus->dispatch(new RegisterAsset(
            assetNo: 'EQ-REBUILD-1',
            name: 'タブレット',
            category: 'PC',
            serialNumber: null,
            managementType: AssetManagementType::LENDING,
            lendingMethod: AssetLendingMethod::APPROVAL,
            defaultLocationText: null,
            notes: null,
            registeredByUserId: $backoffice->id,
        ));
        $draft = $bus->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'asset_loan',
            applicantUserId: $applicant->id,
            title: 'タブレット貸出申請',
            formData: ['asset_id' => $asset->id, 'purpose' => '会議'],
            approverUserId: $approver->id,
        ));
        $bus->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $draft->id,
            submittedByUserId: $applicant->id,
            approverUserId: $approver->id,
        ));

        $linkBefore = $this->links();
        $loanBefore = $this->loans();
        $this->assertCount(1, $linkBefore);
        $this->assertCount(1, $loanBefore);

        app(ReadModelRebuilder::class)->rebuild(false);

        // 作成日時・更新日時は作り直しの時刻になるため、内容の列だけを比べる。
        $this->assertSame($linkBefore, $this->links());
        $this->assertSame($loanBefore, $this->loans());
    }

    /** @return list<array<string, mixed>> */
    private function links(): array
    {
        return AssetLoanWorkflowLink::query()->orderBy('workflow_request_id')->get()
            ->map(fn (AssetLoanWorkflowLink $link) => collect($link->getAttributes())->except(['created_at', 'updated_at'])->all())
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function loans(): array
    {
        return AssetLoanRequest::query()->orderBy('id')->get()
            ->map(fn (AssetLoanRequest $loan) => collect($loan->getAttributes())->except(['created_at', 'updated_at'])->all())
            ->values()->all();
    }
}
