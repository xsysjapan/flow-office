<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OAuth2クライアントの状態(信頼・ブロック・リフレッシュトークンの更新方式。Projection。正は`oauth_client.*`イベント。
 * docs/changesets/20261227-oauth-client-trust 仕様確定事項A.4)。
 * 主キーはmcpが発番した`client_id`。外部キーは置かない(作り直しは全表を空にして再生するため)。
 * 旧`mcp_trusted_clients`・`mcp_trusted_destinations`は、移行(後続の運用コマンド)の後に別のマイグレーションで削除する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_client_states', function (Blueprint $table) {
            $table->string('client_id')->primary();
            $table->string('client_name');
            $table->json('redirect_uris');
            $table->boolean('trusted')->default(false);
            $table->string('trust_basis', 32)->default('none');
            $table->json('rule_snapshots');
            $table->boolean('blocked')->default(false);
            $table->string('refresh_token_policy', 16)->default('rotate');
            $table->boolean('is_confidential')->nullable();
            $table->dateTime('recorded_at');
            $table->uuid('trusted_changed_by_user_id')->nullable();
            $table->string('trusted_changed_by_user_name')->nullable();
            $table->dateTime('trusted_changed_at')->nullable();
            $table->uuid('blocked_changed_by_user_id')->nullable();
            $table->string('blocked_changed_by_user_name')->nullable();
            $table->dateTime('blocked_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_client_states');
    }
};
