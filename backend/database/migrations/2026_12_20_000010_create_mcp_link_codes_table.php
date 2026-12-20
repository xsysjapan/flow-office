<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MCP連携のワンタイムコード(認証手続きの保持領域。docs/16-database-schema.md)。
 * 連携の許可の正は`application_integration.registered`イベントで、この表は承認ページから
 * `mcp/`へ平文トークンを1回だけ受け渡すための一時的な保管に過ぎない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_link_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code_hash', 64)->unique('mcp_link_codes_code_hash_unique');
            $table->string('nonce')->unique('mcp_link_codes_nonce_unique');
            // 外部キーにしない: ReadModelの作り直しは`application_integrations`を空にするため、カスケードで
            // コードの行が消える・TRUNCATEが拒否されるのを避ける(device_heartbeatsと同じ考え方)。
            $table->uuid('integration_id')->index('mcp_link_codes_integration_id_index');
            $table->text('encrypted_token')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_link_codes');
    }
};
