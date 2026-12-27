<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 認定の依頼の対応表に、依頼時点のリダイレクトURI(`redirect_uris`)を持つ(docs/changesets/20261227-trusted-destination 決定7)。
 * 承認の時点で、そのクライアントの接続先を認定するために使う。旧い依頼はnull(接続先の記録なし)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_trust_request_links', function (Blueprint $table) {
            $table->json('redirect_uris')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mcp_trust_request_links', function (Blueprint $table) {
            $table->dropColumn('redirect_uris');
        });
    }
};
