<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * 自前OAuth(league/oauth2-serverを直接利用)の旧oauth_*テーブルを廃止する。
 * laravel/mcp + Laravel Passport への置き換えで、Passportの同名テーブルを次のmigrationで作り直す
 * (本番では旧テーブルが既に存在するため、createの前に必ずdropする)。
 * 旧テーブルの発行済みトークン・クライアントは全て失効し、全社員が再接続になる(docs/changesets/20261220-ai-connector-mcp)。
 * 旧create migrationは履歴として残す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('oauth_refresh_tokens');
        Schema::dropIfExists('oauth_access_tokens');
        Schema::dropIfExists('oauth_auth_codes');
        Schema::dropIfExists('oauth_clients');
    }

    public function down(): void
    {
        // 旧テーブルは復元しない(置き換え前の自前OAuthは廃止済み)。
    }
};
