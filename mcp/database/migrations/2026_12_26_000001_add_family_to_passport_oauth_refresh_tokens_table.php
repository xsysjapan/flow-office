<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * リフレッシュトークンの系列(family)・親子・使用日時・失効理由を足す
 * (docs/changesets/20261226-refresh-token-reuse-detection 決定1・2・6)。
 *
 * - family_id: 系列のID(認可コード交換で発行した最初のトークンのIDを引き継ぐ)。再利用検知で系列全体を失効する。
 * - parent_id: 更新で入れ替えた親のID。
 * - used_at: 更新で入れ替えられた(使用済みの)日時。使用済みのトークンの再送=再利用の判定に使う。
 * - revoked_reason: 失効の理由(rotated・reuse_detected・revoked_other)。
 *
 * 既存の行はバックフィルしない(決定7。系列のない既存の行は更新時に系列を持つ)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_refresh_tokens', function (Blueprint $table) {
            $table->char('family_id', 80)->nullable()->index();
            $table->char('parent_id', 80)->nullable();
            $table->timestamp('used_at')->nullable();
            $table->string('revoked_reason', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('oauth_refresh_tokens', function (Blueprint $table) {
            $table->dropIndex(['family_id']);
            $table->dropColumn(['family_id', 'parent_id', 'used_at', 'revoked_reason']);
        });
    }
};
