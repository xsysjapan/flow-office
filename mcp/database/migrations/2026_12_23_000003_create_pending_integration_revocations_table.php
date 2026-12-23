<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * backendへ送れなかった連携の失効通知(token_revoked・replaced)の再送待ち。mcp/自身のDBにのみ置く。
 * 再送は mcp:retry-revocation-notices(5分ごと)が next_attempt_at の来た行を送る。上限12回で破棄する。
 * owner_email は backend の照合に必要なため保存する(ログには出さない)。索引名は MySQL の64文字制限に収まるよう明示する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_integration_revocations', function (Blueprint $table) {
            $table->id();
            $table->string('integration_id', 64);
            $table->string('owner_email', 320);
            $table->string('reason', 32);
            $table->string('replaced_by', 64)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at');
            $table->smallInteger('last_status')->nullable();
            $table->timestamps();

            $table->index('next_attempt_at', 'pending_integration_revocations_next_attempt_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_integration_revocations');
    }
};
