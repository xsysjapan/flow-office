<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * mcp_user_backend_tokens.granted_scopes を削除する。許可範囲はbackendの連携トークンのability
 * (`/access/me` の `token_scopes`)が正で、mcp/側で二重管理しない(連携の縮小・拡大をbackendで即時反映するため)。
 * mcpとbackendは同時にデプロイする前提で、旧方式(granted_scopes)への互換は持たない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_user_backend_tokens', function (Blueprint $table) {
            $table->dropColumn('granted_scopes');
        });
    }

    public function down(): void
    {
        // 削除した値は復元できない(許可範囲の正はbackend)。ロールバック用に空の列だけを戻す。
        Schema::table('mcp_user_backend_tokens', function (Blueprint $table) {
            $table->json('granted_scopes')->nullable();
        });
    }
};
