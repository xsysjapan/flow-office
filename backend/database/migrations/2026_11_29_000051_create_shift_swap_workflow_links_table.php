<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ワークフローID→振替休日申請の対応表(shift_swap_workflow_links。振替休日文脈が持つ)。
 * ShiftSwapWorkflowLinkProjector が workflow_request.drafted(subjectType=shift_swap_request)から作る。
 * 派生データ(イベントから再生成可能)。主キーはワークフローのUUID(イベントの集約IDと同じ値)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_swap_workflow_links', function (Blueprint $table) {
            $table->uuid('workflow_request_id')->primary();
            $table->uuid('shift_swap_request_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_swap_workflow_links');
    }
};
