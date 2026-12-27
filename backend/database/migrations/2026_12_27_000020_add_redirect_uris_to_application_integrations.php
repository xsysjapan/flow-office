<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MCP連携の署名のリダイレクトURI(`redirect_uris`)を連携の行に持つ(docs/changesets/20261227-trusted-destination 決定9)。
 * 接続先の認定の判定(リフレッシュトークンの扱いの導出)に使う。個人トークン・旧イベント由来の行はnull(接続先の記録なし)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_integrations', function (Blueprint $table) {
            $table->json('redirect_uris')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('application_integrations', function (Blueprint $table) {
            $table->dropColumn('redirect_uris');
        });
    }
};
