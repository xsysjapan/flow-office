<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 監査ログに、backendの最初の失敗のHTTPステータスとパス(クエリ・ID除去済み)を追加する。
 * 失効(result='revoked')の原因を後から特定するため。トークン・入力値・クエリは保存しない。
 * 索引・外部キーは付けない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_audit_logs', function (Blueprint $table) {
            $table->unsignedSmallInteger('backend_status')->nullable();
            $table->string('backend_path', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mcp_audit_logs', function (Blueprint $table) {
            $table->dropColumn(['backend_status', 'backend_path']);
        });
    }
};
