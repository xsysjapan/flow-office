<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 監査ログに detail(255文字・null可)を追加する。現在の用途は、resource 検査(tool_name='oauth/resource')で
 * 受信した resource の値(制御文字除去済み)。トークン・コード・クエリ全体は保存しない。索引・外部キーは付けない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_audit_logs', function (Blueprint $table) {
            $table->string('detail', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mcp_audit_logs', function (Blueprint $table) {
            $table->dropColumn('detail');
        });
    }
};
