<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 認証キーの削除(論理削除)。削除した行は一覧・身元解決から除外するが、行・イベントは残す
 * (changeset 20261224-auth-key-disable-enable-delete 決定5・7)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('authentication_keys', function (Blueprint $table) {
            $table->dateTime('deleted_at')->nullable()->after('disabled_at');
        });
    }

    public function down(): void
    {
        Schema::table('authentication_keys', function (Blueprint $table) {
            $table->dropColumn('deleted_at');
        });
    }
};
