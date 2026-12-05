<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 承認済みの休暇の取消の申請(段階③c)の読み取り側の列。全て派生データ(イベントから再生成可能)。
 *
 * - leave_request_workflow_links.purpose: ワークフローが休暇の「申請」か「取消の申請」か。既存の行は申請。
 * - {paid,special,compensatory}_leave_requests.cancellation_*: 休暇の申請に対する取消の申請の最新
 *   (ワークフローID・状態 submitted/approved/returned/cancelled)。休暇の文脈が自分のイベントから持つ。
 * - attendance_day_leaves.cancellation_status: 勤怠の休暇ビュー。取消の申請中なら submitted。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_request_workflow_links', function (Blueprint $table) {
            $table->string('purpose', 20)->default('request')->after('leave_request_id');
        });

        foreach (['paid_leave_requests', 'special_leave_requests', 'compensatory_leave_requests'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->uuid('cancellation_workflow_request_id')->nullable();
                $table->string('cancellation_status', 20)->nullable();
            });
        }

        Schema::table('attendance_day_leaves', function (Blueprint $table) {
            $table->string('cancellation_status', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_day_leaves', function (Blueprint $table) {
            $table->dropColumn('cancellation_status');
        });

        foreach (['paid_leave_requests', 'special_leave_requests', 'compensatory_leave_requests'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn(['cancellation_workflow_request_id', 'cancellation_status']);
            });
        }

        Schema::table('leave_request_workflow_links', function (Blueprint $table) {
            $table->dropColumn('purpose');
        });
    }
};
