<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 勤怠の振替休日ビュー(attendance_shift_swap_requests)。
 *
 * 振替休日申請文脈(shift_swap.*)のイベントから AttendanceShiftSwapRequestProjector が作る派生データ(再生成可能)。
 * 月次勤怠の提出ガード(申請中の振替休日)と、承認時の勤務予定の入れ替え(勤怠文脈のReactor)の入力に使う。
 * 承認・差戻し・取消でも行は削除せず、status を変える(承認後も日付を保持する)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_shift_swap_requests', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('request_id')->unique('attendance_shift_swap_requests_request_id_unique');
            $table->uuid('employee_id');
            $table->date('target_date');
            $table->date('substitute_date');
            $table->string('status'); // pending, approved, returned, cancelled
            $table->timestamps();

            $table->index(['employee_id', 'status'], 'attendance_shift_swap_requests_employee_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_shift_swap_requests');
    }
};
