<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MCP連携の登録時の署名情報(client_id・verified・要求範囲)を連携の行に持つ(docs/16-database-schema.md。
 * 許可する操作の拡大の検査に使う。changesets/20261220-integration-scope-edit 決定8)。
 * 個人トークン・旧イベント由来の行はnull。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_integrations', function (Blueprint $table) {
            $table->string('client_id')->nullable();
            $table->boolean('is_client_verified')->nullable();
            $table->json('claim_scopes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('application_integrations', function (Blueprint $table) {
            $table->dropColumn(['client_id', 'is_client_verified', 'claim_scopes']);
        });
    }
};
