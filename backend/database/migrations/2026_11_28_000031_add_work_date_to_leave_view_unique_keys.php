<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 期間・複数日の休暇申請は日ごとに行を持つため、休暇ビュー・出勤率の入力ビューの一意のキーに work_date を加える
 * ((leave_kind, leave_request_id) → (leave_kind, leave_request_id, work_date))。
 *
 * - attendance_day_leaves(勤怠の休暇ビュー)
 * - leave_attendance_rate_leaves(有給の出勤率の入力)
 * - special_leave_attendance_rate_leaves(特別休暇の出勤率の入力。旧キー名は明示名)
 *
 * いずれも外部キーは付いておらず、旧い一意制約は他の外部キーの索引に使われない。新しい一意制約の名前は
 * 自動名だとMySQLの64文字制限を超えるため明示する。これらは派生データで、中身は変えない(行は1日=1行のまま)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_day_leaves', function (Blueprint $table) {
            $table->dropUnique(['leave_kind', 'leave_request_id']);
            $table->unique(['leave_kind', 'leave_request_id', 'work_date'], 'att_day_leaves_kind_request_date_unique');
        });

        Schema::table('leave_attendance_rate_leaves', function (Blueprint $table) {
            $table->dropUnique(['leave_kind', 'leave_request_id']);
            $table->unique(['leave_kind', 'leave_request_id', 'work_date'], 'att_rate_leaves_kind_request_date_unique');
        });

        Schema::table('special_leave_attendance_rate_leaves', function (Blueprint $table) {
            $table->dropUnique('sl_att_rate_leaves_kind_request_unique');
            $table->unique(['leave_kind', 'leave_request_id', 'work_date'], 'sl_att_rate_leaves_kind_request_date_unique');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_day_leaves', function (Blueprint $table) {
            $table->dropUnique('att_day_leaves_kind_request_date_unique');
            $table->unique(['leave_kind', 'leave_request_id']);
        });

        Schema::table('leave_attendance_rate_leaves', function (Blueprint $table) {
            $table->dropUnique('att_rate_leaves_kind_request_date_unique');
            $table->unique(['leave_kind', 'leave_request_id']);
        });

        Schema::table('special_leave_attendance_rate_leaves', function (Blueprint $table) {
            $table->dropUnique('sl_att_rate_leaves_kind_request_date_unique');
            $table->unique(['leave_kind', 'leave_request_id'], 'sl_att_rate_leaves_kind_request_unique');
        });
    }
};
