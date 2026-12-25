<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 業務側の「却下による差戻し」の印(changeset 20261224-rejection-display-business)。状態は returned のまま、
 * 読み取り側だけが「却下」と表示するための列。全て派生データ(イベントから再生成可能)。
 *
 * - {paid,special,compensatory}_leave_requests.is_rejection / cancellation_is_rejection: 休暇の申請・取消の申請が却下による差戻しか。
 * - shift_swap_requests.is_rejection / attendance_months.is_rejection / expense_claims.is_rejection: 同上。
 *
 * 既定値 false。印なしの既存のイベントは差戻しとして読む(公開前のため、却下由来の差戻しは存在しない前提)。
 */
return new class extends Migration
{
    /** @var list<string> */
    private const LEAVE_TABLES = ['paid_leave_requests', 'special_leave_requests', 'compensatory_leave_requests'];

    /** @var list<string> */
    private const OTHER_TABLES = ['shift_swap_requests', 'attendance_months', 'expense_claims'];

    public function up(): void
    {
        foreach (self::LEAVE_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->boolean('is_rejection')->default(false);
                $table->boolean('cancellation_is_rejection')->default(false);
            });
        }

        foreach (self::OTHER_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->boolean('is_rejection')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach (self::LEAVE_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn(['is_rejection', 'cancellation_is_rejection']);
            });
        }

        foreach (self::OTHER_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('is_rejection');
            });
        }
    }
};
