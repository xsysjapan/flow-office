<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ワークフローID→バックオフィスの設定(backoffice_workflow_task_settings。バックオフィス文脈が持つ)。
 * BackOfficeWorkflowTaskSettingProjector が workflow_request.drafted の backofficeTaskSettings(申請時点の値)から、
 * requiresTask=true の申請だけ作る。承認を受けるタスクの作成・ステータス遷移の判定は、この表だけで行う(申請種別マスタを読まない)。
 * 派生データ(イベントから再生成可能)。主キーはワークフローのUUID。
 * allowed_status_transitions は遷移マスタ(状態 => 次に移れる状態の配列)。null は制限なし。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backoffice_workflow_task_settings', function (Blueprint $table) {
            $table->uuid('workflow_request_id')->primary();
            $table->string('task_type');
            $table->string('assigned_department')->nullable();
            $table->string('request_type_name');
            $table->json('allowed_status_transitions')->nullable();
            $table->string('title');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backoffice_workflow_task_settings');
    }
};
