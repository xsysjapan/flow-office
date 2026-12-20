<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * mcp_user_backend_tokens を (mcp_user_id, passport_client_id) 単位に作り直す。
 * 旧テーブルはmcp_userごと1行で、/linkに貼り付けた個人連携トークンを保持していた。/linkは廃止され
 * 旧OAuthクライアントも全て失効するため、旧行は使い道が無い(そのトークンはbackendで
 * 個人API連携として引き続き有効。mcp/側のコピーだけを捨てる)。
 * 索引・一意制約・外部キーは、MySQLの64文字制限を避けるため明示名を付ける。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('mcp_user_backend_tokens');

        Schema::create('mcp_user_backend_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mcp_user_id')->constrained('mcp_users', 'id', 'mcp_ubt_user_fk')->cascadeOnDelete();
            $table->foreignUuid('passport_client_id')->constrained('oauth_clients', 'id', 'mcp_ubt_client_fk')->cascadeOnDelete();
            $table->text('encrypted_token');
            $table->json('granted_scopes');
            $table->string('integration_id', 64)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['mcp_user_id', 'passport_client_id'], 'mcp_ubt_user_client_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_user_backend_tokens');
    }
};
