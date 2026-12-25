<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 打刻の「時刻指定」の区別(変更セット 20261224-punch-time-specified 決定1・2)。
 * 押した瞬間の時刻(false)か、利用者が時刻を指定した打刻(true)かを記録する。
 * 過去の打刻は旧コードの書き手で決められない分だけ運用コマンド(attendance:backfill-punch-time-specified)で
 * イベントを作り直して反映する。決められない過去の行はnullのまま(推測で埋めない)。
 * nullにするのは、旧イベントに項目が無いことを表すため(docs/16-database-schema.md)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->boolean('is_time_specified')->nullable()->after('is_offline');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->dropColumn('is_time_specified');
        });
    }
};
