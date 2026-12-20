<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MCPツール呼び出しの技術的な監査ログ(業務の正データではない。業務の変更はbackendのイベントが正)。
 * トークン・入力値の本文・休暇理由等は保存しない。保持90日(mcp:prune-audit-logs)。
 * tool_name は execute_tools 経由でも実ツール名を保存する。DCRで拒否した登録は
 * tool_name='dcr_register'、result='forbidden'で client_name・redirect_host とともに記録する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 64)->nullable();
            $table->unsignedBigInteger('mcp_user_id')->nullable();
            $table->string('client_id', 64)->nullable();
            $table->string('tool_name', 100);
            $table->string('result', 20);
            $table->string('protocol_version', 20)->nullable();
            $table->string('client_name')->nullable();
            $table->string('redirect_host')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at', 'mcp_audit_logs_created_at_index');
            $table->index(['mcp_user_id', 'created_at'], 'mcp_audit_logs_user_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_audit_logs');
    }
};
