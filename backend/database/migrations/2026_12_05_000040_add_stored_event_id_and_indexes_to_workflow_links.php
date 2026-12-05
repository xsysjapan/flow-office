<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 経費・月次勤怠の対応表に stored_event_id(workflow_request.drafted を記録した stored_events の id)と
 * (対象ID, stored_event_id)の複合索引を足し、振替休日の対応表に対象IDの索引を足す。
 * 同じ対象に再申請で複数のワークフローが紐づくとき、stored_event_id が最大の行を最新とする
 * (stored_events.created_at は秒精度で同一秒の順序が決まらないため)。
 * 既存行の stored_event_id は read-models:rebuild で埋める(migration ではデータを補正しない)。
 * stored_event_id は ReadModelFingerprinter の比較から除かれる列名。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_claim_workflow_links', function (Blueprint $table) {
            $table->unsignedBigInteger('stored_event_id')->nullable()->after('claim_id');
            $table->index(['claim_id', 'stored_event_id'], 'expense_claim_wf_links_claim_event_index');
        });

        Schema::table('attendance_month_workflow_links', function (Blueprint $table) {
            $table->unsignedBigInteger('stored_event_id')->nullable()->after('attendance_month_id');
            $table->index(['attendance_month_id', 'stored_event_id'], 'attendance_month_wf_links_month_event_index');
        });

        Schema::table('shift_swap_workflow_links', function (Blueprint $table) {
            $table->index('shift_swap_request_id', 'shift_swap_wf_links_request_index');
        });
    }

    public function down(): void
    {
        Schema::table('shift_swap_workflow_links', function (Blueprint $table) {
            $table->dropIndex('shift_swap_wf_links_request_index');
        });

        Schema::table('attendance_month_workflow_links', function (Blueprint $table) {
            $table->dropIndex('attendance_month_wf_links_month_event_index');
            $table->dropColumn('stored_event_id');
        });

        Schema::table('expense_claim_workflow_links', function (Blueprint $table) {
            $table->dropIndex('expense_claim_wf_links_claim_event_index');
            $table->dropColumn('stored_event_id');
        });
    }
};
