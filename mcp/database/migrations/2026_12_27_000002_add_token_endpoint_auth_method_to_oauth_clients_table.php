<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * oauth_clients に認証方式(token_endpoint_auth_method: none・client_secret_basic・client_secret_post)を加える
 * (docs/changesets/20261227-oauth-client-auth-method)。
 *
 * 既存の行は、旧コードで種別の正だった secret の有無から設定する(書き手は他に無い):
 * secret が NULL か空 → none(公開)、ありの行 → client_secret_basic(機密)。
 *
 * 既定値 'none' は既存行の埋め戻しのためで、以後の作成は McpClient の creating フックが必ず設定する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->string('token_endpoint_auth_method', 32)->default('none');
        });

        DB::table('oauth_clients')
            ->where(fn (Builder $query) => $query->whereNull('secret')->orWhere('secret', ''))
            ->update(['token_endpoint_auth_method' => 'none']);

        DB::table('oauth_clients')
            ->whereNotNull('secret')
            ->where('secret', '!=', '')
            ->update(['token_endpoint_auth_method' => 'client_secret_basic']);
    }

    public function down(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->dropColumn('token_endpoint_auth_method');
        });
    }
};
