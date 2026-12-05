<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ワークフローID→勤怠確定取消依頼の対応表(attendance_confirmation_revert_workflow_links。勤怠文脈が持つ)。
 * 確定取消依頼は subject を持たない汎用の申請種別(requestTypeCode=attendance_confirmation_revert)のため、
 * AttendanceWorkflowLinkProjector が workflow_request.drafted から申請者・対象年月・理由を写す(form_dataの項目)。
 * 派生データ(イベントから再生成可能)。主キーはワークフローのUUID(イベントの集約IDと同じ値)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_confirmation_revert_workflow_links', function (Blueprint $table) {
            $table->uuid('workflow_request_id')->primary();
            // 外部キーは付けない(自動名が64文字を超えるため。派生データで申請者の存在は問わない)。
            $table->uuid('applicant_user_id');
            $table->string('target_year_month', 7);
            $table->text('reason');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_confirmation_revert_workflow_links');
    }
};
