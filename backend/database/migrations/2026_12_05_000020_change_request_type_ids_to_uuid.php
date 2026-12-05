<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 申請種別(request_types)を種別ごとに集約(イベント化)にするため、主キーと workflow_requests.request_type_id の列の型を
 * 文字列(UUID)に変える(変更セット 20261205-request-type-events 論点3)。あわせて廃止済みの export_amount_field 列を削除する。
 *
 * 列の型の変更と列の削除だけを行う。既存の行の値は '1','2' のまま(データの補正・移行は運用コマンド events:migrate-request-types で
 * 行い、このマイグレーションでは行わない)。MySQLでは外部キーが参照列の型と一致している必要があるため、先に子の外部キーを外し、
 * 親と子の列の型を変えてから外部キーを付け直す。request_type_id は subject 付きの申請では null のため nullable を維持する。
 *
 * down は UUID の値が入った行があると失敗する(bigint に戻せないため)。データが無い状態での往復は通る。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_requests', function (Blueprint $table) {
            $table->dropForeign(['request_type_id']);
        });

        Schema::table('request_types', function (Blueprint $table) {
            $table->uuid('id')->change();
        });
        Schema::table('workflow_requests', function (Blueprint $table) {
            $table->uuid('request_type_id')->nullable()->change();
        });

        Schema::table('workflow_requests', function (Blueprint $table) {
            $table->foreign('request_type_id')->references('id')->on('request_types');
        });

        Schema::table('request_types', function (Blueprint $table) {
            $table->dropColumn('export_amount_field');
        });
    }

    public function down(): void
    {
        Schema::table('request_types', function (Blueprint $table) {
            $table->string('export_amount_field')->nullable()->after('backoffice_department');
        });

        Schema::table('workflow_requests', function (Blueprint $table) {
            $table->dropForeign(['request_type_id']);
        });

        Schema::table('request_types', function (Blueprint $table) {
            $table->id()->change();
        });
        Schema::table('workflow_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('request_type_id')->nullable()->change();
        });

        Schema::table('workflow_requests', function (Blueprint $table) {
            $table->foreign('request_type_id')->references('id')->on('request_types');
        });
    }
};
