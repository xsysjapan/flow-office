<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * リフレッシュ要求(/oauth/token の grant_type=refresh_token)1回につき1行の詳細な記録(調査用・一時的)。
 * docs/changesets/20261227-refresh-attempt-log。mcp/自身のDBにのみ置く(外部キーなし。他のテーブルから参照しない)。
 *
 * 追記のみ。自動削除は実装しない(調査が終わったら手で DROP TABLE する。docs/27)。
 * トークン・リフレッシュトークン・client_secret・リクエスト本文は保存しない(token_ref は一方向の短い印)。
 * 索引名は MySQL の64文字制限に収まるよう明示する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 36);
            $table->dateTime('received_at', 3);
            $table->dateTime('finished_at', 3);
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('backend_check_ms')->nullable();
            $table->string('outcome', 16);
            $table->string('reason', 64)->nullable();
            $table->unsignedSmallInteger('http_status');
            $table->string('client_id', 64)->nullable();
            $table->unsignedBigInteger('mcp_user_id')->nullable();
            $table->char('family_id', 80)->nullable();
            $table->unsignedSmallInteger('generation')->nullable();
            $table->char('token_ref', 16)->nullable();
            $table->char('new_token_ref', 16)->nullable();
            $table->string('presented_state', 16)->nullable();
            $table->decimal('seconds_since_used', 12, 3)->nullable();
            $table->unsignedSmallInteger('inflight_same_token')->nullable();
            $table->string('remote_ip', 45)->nullable();
            $table->string('forwarded_for', 255)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('http_protocol', 16)->nullable();
            $table->string('connection_header', 64)->nullable();
            $table->unsignedBigInteger('content_length')->nullable();

            $table->index('request_id', 'oauth_refresh_attempts_request_id_idx');
            $table->index('received_at', 'oauth_refresh_attempts_received_at_idx');
            $table->index('token_ref', 'oauth_refresh_attempts_token_ref_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_refresh_attempts');
    }
};
