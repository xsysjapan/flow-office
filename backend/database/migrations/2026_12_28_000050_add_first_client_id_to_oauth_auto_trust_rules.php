<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 自動作成されたルールのきっかけになったOAuth2クライアントのID(`oauth_auto_trust_rule.registered`の`firstClientId`)。
 * 管理者登録・移行のルールはnull。ReadModelなので、イベントから作り直せる。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_auto_trust_rules', function (Blueprint $table) {
            $table->string('first_client_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('oauth_auto_trust_rules', function (Blueprint $table) {
            $table->dropColumn('first_client_id');
        });
    }
};
