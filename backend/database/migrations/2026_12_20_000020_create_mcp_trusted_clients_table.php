<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 組織が認定しているMCPクライアント(Projection。正は`mcp_client.trusted`/`mcp_client.untrusted`イベント)。
 * `client_id`をキーにする(redirect URI・名前が変わっても別クライアントとして扱う)。
 * 外部キーは置かない(ReadModelの作り直しは全表を空にして再生するため)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_trusted_clients', function (Blueprint $table) {
            $table->string('client_id')->primary();
            $table->string('client_name');
            $table->string('redirect_host');
            $table->uuid('trusted_by_user_id');
            $table->string('trusted_by_user_name');
            $table->dateTime('trusted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_trusted_clients');
    }
};
