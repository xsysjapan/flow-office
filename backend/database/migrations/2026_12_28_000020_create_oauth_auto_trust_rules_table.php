<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 自動信頼ルール(リダイレクトURLごとの初期設定。Projection。正は`oauth_auto_trust_rule.*`イベント。
 * docs/changesets/20261227-oauth-client-trust 仕様確定事項B.5)。
 *
 * 主キーは正規化したURLから決まるUUIDv5(`rule_id`)。URLの一意性は主キーで保証するため、`redirect_url`には一意索引を付けない
 * (URLは最大2048字で、MySQLの索引の長さの上限を超えるため)。外部キーは置かない(作り直しは全表を空にして再生するため)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_auto_trust_rules', function (Blueprint $table) {
            $table->string('rule_id', 36)->primary();
            $table->text('redirect_url');
            $table->string('label');
            $table->boolean('initial_trusted')->default(false);
            $table->string('initial_refresh_token_policy', 16)->default('rotate');
            $table->string('source', 16);
            $table->uuid('created_by_user_id')->nullable();
            $table->string('created_by_user_name')->nullable();
            $table->dateTime('created_at');
            $table->uuid('initial_state_changed_by_user_id')->nullable();
            $table->string('initial_state_changed_by_user_name')->nullable();
            $table->dateTime('initial_state_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_auto_trust_rules');
    }
};
