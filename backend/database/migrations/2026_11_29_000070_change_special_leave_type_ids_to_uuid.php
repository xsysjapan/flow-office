<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 特別休暇の種別を種別ごとに集約(イベント化)にするため、種別の主キーと、種別IDを持つ全ての表の列の型を
 * 文字列(UUID)に変える(変更セット 20261129-special-leave-type-events 論点2)。
 *
 * 列の型の変更だけを行う。既存の行の値は '1','2' のまま(データの補正・移行は運用コマンドで行い、このマイグレーションでは
 * 行わない)。MySQLでは外部キーが参照列の型と一致している必要があるため、先に子の外部キーを外し、親と子の列の型を変えてから
 * 外部キーを付け直す。FKを持たない2表(勤怠の休暇・不足)は型の変更だけを行う。
 *
 * attendance_day_leaves.special_leave_type_id は種別ではない休暇の行では null のため、nullable を必ず付ける。
 *
 * down は UUID の値が入った行があると失敗する(bigint・integer に戻せないため)。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. 子の外部キーを外す(列指定で撤去する。SQLiteは名前指定のdropに対応しないため。MySQLでも同じ形が使える)。
        Schema::table('special_leave_grant_rules', function (Blueprint $table) {
            $table->dropForeign(['special_leave_type_id']);
        });
        Schema::table('special_leave_requests', function (Blueprint $table) {
            $table->dropForeign(['special_leave_type_id']);
        });
        Schema::table('special_leave_grants', function (Blueprint $table) {
            $table->dropForeign(['special_leave_type_id']);
        });

        // 2. 親と子の列の型を文字列(UUID)にする。
        Schema::table('special_leave_types', function (Blueprint $table) {
            $table->uuid('id')->change();
        });
        Schema::table('special_leave_grant_rules', function (Blueprint $table) {
            $table->uuid('special_leave_type_id')->change();
        });
        Schema::table('special_leave_requests', function (Blueprint $table) {
            $table->uuid('special_leave_type_id')->change();
        });
        Schema::table('special_leave_grants', function (Blueprint $table) {
            $table->uuid('special_leave_type_id')->change();
        });
        Schema::table('attendance_special_leave_shortages', function (Blueprint $table) {
            $table->uuid('special_leave_type_id')->change();
        });
        Schema::table('attendance_day_leaves', function (Blueprint $table) {
            $table->uuid('special_leave_type_id')->nullable()->change();
        });

        // 3. 子の外部キーを付け直す。
        Schema::table('special_leave_grant_rules', function (Blueprint $table) {
            $table->foreign('special_leave_type_id')->references('id')->on('special_leave_types')->cascadeOnDelete();
        });
        Schema::table('special_leave_requests', function (Blueprint $table) {
            $table->foreign('special_leave_type_id')->references('id')->on('special_leave_types');
        });
        Schema::table('special_leave_grants', function (Blueprint $table) {
            $table->foreign('special_leave_type_id')->references('id')->on('special_leave_types');
        });
    }

    public function down(): void
    {
        Schema::table('special_leave_grant_rules', function (Blueprint $table) {
            $table->dropForeign(['special_leave_type_id']);
        });
        Schema::table('special_leave_requests', function (Blueprint $table) {
            $table->dropForeign(['special_leave_type_id']);
        });
        Schema::table('special_leave_grants', function (Blueprint $table) {
            $table->dropForeign(['special_leave_type_id']);
        });

        Schema::table('special_leave_types', function (Blueprint $table) {
            $table->id()->change();
        });
        Schema::table('special_leave_grant_rules', function (Blueprint $table) {
            $table->unsignedBigInteger('special_leave_type_id')->change();
        });
        Schema::table('special_leave_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('special_leave_type_id')->change();
        });
        Schema::table('special_leave_grants', function (Blueprint $table) {
            $table->unsignedBigInteger('special_leave_type_id')->change();
        });
        Schema::table('attendance_special_leave_shortages', function (Blueprint $table) {
            $table->unsignedBigInteger('special_leave_type_id')->change();
        });
        Schema::table('attendance_day_leaves', function (Blueprint $table) {
            $table->integer('special_leave_type_id')->nullable()->change();
        });

        Schema::table('special_leave_grant_rules', function (Blueprint $table) {
            $table->foreign('special_leave_type_id')->references('id')->on('special_leave_types')->cascadeOnDelete();
        });
        Schema::table('special_leave_requests', function (Blueprint $table) {
            $table->foreign('special_leave_type_id')->references('id')->on('special_leave_types');
        });
        Schema::table('special_leave_grants', function (Blueprint $table) {
            $table->foreign('special_leave_type_id')->references('id')->on('special_leave_types');
        });
    }
};
