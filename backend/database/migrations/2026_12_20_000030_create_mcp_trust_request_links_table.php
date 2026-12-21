<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MCPクライアントの認定の依頼(申請)とクライアントの対応表(Projection。正は`workflow_request.*`と`mcp_client.trust_requested`イベント)。
 * 承認待ちの判定・重複検査・許可画面の`pending_trust_request`に使う(Integration文脈がworkflow_requestsを読まないため。原則15)。
 * 主キーはワークフローのUUID。外部キーは置かない(ReadModelの作り直しは全表を空にして再生するため)。
 * インデックス名は明示する(自動名がMySQLの64文字を超えないように)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_trust_request_links', function (Blueprint $table) {
            $table->uuid('workflow_request_id')->primary();
            $table->string('client_id');
            $table->string('client_name');
            $table->string('redirect_host');
            $table->uuid('requester_user_id');
            $table->uuid('approver_user_id')->nullable();
            $table->text('purpose');
            $table->string('status', 20);
            $table->index(['client_id', 'requester_user_id', 'status'], 'mcp_trust_req_links_client_req_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_trust_request_links');
    }
};
