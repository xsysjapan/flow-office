<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 組織が認定している接続先(リダイレクトURI)の一覧(Projection。正は`mcp_destination.trusted`/`untrusted`/`refresh_policy_changed`
 * イベント。docs/changesets/20261227-trusted-destination 決定3)。
 *
 * 主キーは接続先のURLから決まるUUIDv5(`destination_id`)。URLの一意性は主キーで保証するため、`redirect_uri`には一意索引を付けない
 * (URLは最大2048字で、MySQLの索引の長さの上限を超えるため)。外部キーは置かない(作り直しは全表を空にして再生するため)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_trusted_destinations', function (Blueprint $table) {
            $table->string('destination_id', 36)->primary();
            $table->text('redirect_uri');
            $table->string('label');
            $table->string('refresh_token_policy', 16)->default('rotate');
            $table->uuid('trusted_by_user_id');
            $table->string('trusted_by_user_name');
            $table->dateTime('trusted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_trusted_destinations');
    }
};
