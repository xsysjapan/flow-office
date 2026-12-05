<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 勤怠側の特別休暇の種別の読み取りビュー(attendance_special_leave_types)。
 *
 * 特別休暇の種別のイベント(special_leave_type.created・special_leave_type.updated)から、勤怠文脈の
 * AttendanceSpecialLeaveTypeProjectorが作る派生データ(再生成可能)。勤怠の月次集計・休暇の一覧・Export・
 * 特別休暇の残数警告が、特別休暇文脈の表(special_leave_types)を直接読まずにこのビューを読むために置く(原則15)。
 * 主キーは種別のID(集約のUUID)。作り直しは `read-models:rebuild` で埋める(migration ではデータを補正しない)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_special_leave_types', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('name');
            $table->boolean('requires_grant')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_special_leave_types');
    }
};
