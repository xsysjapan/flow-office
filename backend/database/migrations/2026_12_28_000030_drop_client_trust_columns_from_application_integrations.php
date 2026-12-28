<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 連携の行から、信頼の判定に使っていた列(`is_client_verified`・`redirect_uris`)を廃止する
 * (docs/changesets/20261227-oauth-client-trust 仕様確定事項8)。信頼はOAuth2クライアントの状態(`oauth_client_states`)が持つ。
 * 値は`application_integration.registered`イベントに残る(リダイレクトURLは記録の初期評価の入力。`preRegistered`に改名)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_integrations', function (Blueprint $table) {
            $table->dropColumn(['is_client_verified', 'redirect_uris']);
        });
    }

    public function down(): void
    {
        Schema::table('application_integrations', function (Blueprint $table) {
            $table->boolean('is_client_verified')->nullable();
            $table->json('redirect_uris')->nullable();
        });
    }
};
