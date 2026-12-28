<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 管理画面から登録された(`oauth_client.registered`がある)クライアントの目印。登録した管理者のID。
 * 管理画面の一覧の`registered_via`(admin)の判定に使う。ReadModelなので、イベントから作り直せる。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_client_states', function (Blueprint $table) {
            $table->string('registered_by_user_id')->nullable()->after('is_confidential');
        });
    }

    public function down(): void
    {
        Schema::table('oauth_client_states', function (Blueprint $table) {
            $table->dropColumn('registered_by_user_id');
        });
    }
};
