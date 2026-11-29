<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ワークフローID→備品の貸出申請の対応表(asset_loan_workflow_links。備品文脈が持つ)。
 * AssetLoanWorkflowLinkProjector が workflow_request.drafted(requestTypeCode=asset_loan、form_data.asset_id が null でない)から作る。
 * 備品文脈の貸出申請のReactorは、提出のときにこの表だけで貸出申請の行を作る(workflow_requests・request_types を読まない)。
 * 派生データ(イベントから再生成可能)。主キーはワークフローのUUID(イベントの集約IDと同じ値)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_loan_workflow_links', function (Blueprint $table) {
            $table->uuid('workflow_request_id')->primary();
            $table->uuid('asset_id');
            $table->uuid('applicant_user_id');
            $table->text('purpose')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_loan_workflow_links');
    }
};
