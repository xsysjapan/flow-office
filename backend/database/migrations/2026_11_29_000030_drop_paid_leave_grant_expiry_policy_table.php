<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 有給付与の時効の表(`paid_leave_grant_expiry_policy`)を削除する。読み手も書き手も無いため
     * (変更セット 20261129-small-cleanups)。データ補正はしない。作成のマイグレーション
     * (`2026_09_09_100002`・`2026_09_13_000002`)は履歴として残す。
     */
    public function up(): void
    {
        Schema::dropIfExists('paid_leave_grant_expiry_policy');
    }

    public function down(): void
    {
        // 削除した表を復元しない(読み手が無く、復元すべきデータも無い)。
    }
};
