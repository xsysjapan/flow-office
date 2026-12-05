<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 有給の付与ルールを1ルール=1集約(イベント化)にするため、主キーと子の`rule_id`の型を文字列(UUID)に変える
 * (変更セット 20261128-grant-rules-events 論点1・3b)。特別休暇の付与ルールの`2026_11_29_000020_*`と同じ形。
 *
 * 列の型の変更だけを行う。既存の行の値は '1','2' のまま(データの補正・移行は運用コマンドで行い、このマイグレーションでは
 * 行わない)。MySQLでは外部キーが参照列の型と一致している必要があるため、先に子の外部キーを外し、親と子の列の型を変えてから
 * 外部キーを付け直す。
 *
 * down は UUID の値が入った行があると失敗する(bigint に戻せないため)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paid_leave_grant_rule_steps', function (Blueprint $table) {
            // 列指定で撤去する(SQLiteは名前指定のdropに対応しないため。MySQLでも同じ形が使える)。
            $table->dropForeign(['rule_id']);
        });

        Schema::table('paid_leave_grant_rules', function (Blueprint $table) {
            $table->uuid('id')->change();
        });

        Schema::table('paid_leave_grant_rule_steps', function (Blueprint $table) {
            $table->uuid('rule_id')->change();
        });

        Schema::table('paid_leave_grant_rule_steps', function (Blueprint $table) {
            $table->foreign('rule_id')->references('id')->on('paid_leave_grant_rules')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('paid_leave_grant_rule_steps', function (Blueprint $table) {
            $table->dropForeign(['rule_id']);
        });

        Schema::table('paid_leave_grant_rules', function (Blueprint $table) {
            $table->id()->change();
        });

        Schema::table('paid_leave_grant_rule_steps', function (Blueprint $table) {
            $table->unsignedBigInteger('rule_id')->change();
        });

        Schema::table('paid_leave_grant_rule_steps', function (Blueprint $table) {
            $table->foreign('rule_id')->references('id')->on('paid_leave_grant_rules')->cascadeOnDelete();
        });
    }
};
