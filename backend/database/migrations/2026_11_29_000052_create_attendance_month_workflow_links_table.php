<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ワークフローID→月次勤怠の対応表(attendance_month_workflow_links。勤怠文脈が持つ)。
 * AttendanceWorkflowLinkProjector が workflow_request.drafted(subjectType=attendance_month)から作る。
 * 派生データ(イベントから再生成可能)。主キーはワークフローのUUID(イベントの集約IDと同じ値)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_month_workflow_links', function (Blueprint $table) {
            $table->uuid('workflow_request_id')->primary();
            $table->uuid('attendance_month_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_month_workflow_links');
    }
};
