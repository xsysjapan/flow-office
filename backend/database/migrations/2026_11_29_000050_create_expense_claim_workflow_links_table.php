<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ワークフローID→経費精算の対応表(expense_claim_workflow_links。経費精算文脈が持つ)。
 * ExpenseClaimWorkflowLinkProjector が workflow_request.drafted(subjectType=expense_claim)から作る。
 * 経費精算文脈のReactorは、ワークフローの承認・差戻し・取消をこの表だけで経費精算に結び付ける。
 * 派生データ(イベントから再生成可能)。主キーはワークフローのUUID(イベントの集約IDと同じ値)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_claim_workflow_links', function (Blueprint $table) {
            $table->uuid('workflow_request_id')->primary();
            $table->uuid('claim_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_claim_workflow_links');
    }
};
