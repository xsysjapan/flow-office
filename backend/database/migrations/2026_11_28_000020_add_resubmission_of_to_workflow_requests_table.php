<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 「申請し直す」で作った新しいワークフローが、元の(差戻しされた)ワークフローを指す列。
     * WorkflowRequestProjectorがworkflow_request.draftedのresubmissionOfから埋める(再生成可能な派生データ)。
     */
    public function up(): void
    {
        Schema::table('workflow_requests', function (Blueprint $table) {
            $table->uuid('resubmission_of')->nullable()->after('subject_id');
        });
    }

    public function down(): void
    {
        Schema::table('workflow_requests', function (Blueprint $table) {
            $table->dropColumn('resubmission_of');
        });
    }
};
