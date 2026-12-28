<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * 旧い認定のReadModel(`mcp_trusted_clients`・`mcp_trusted_destinations`・`mcp_trust_request_links`)を廃止する
 * (docs/changesets/20261227-oauth-client-trust 仕様確定事項14)。
 * 移行コマンド(`integrations:migrate-oauth-client-trust`)は旧イベントだけを読み、これらの表は読まないため、配備と同時に落としてよい
 * (表はイベントから導かれる派生データ。正はイベント)。戻す(down)ことはできない(旧イベントのクラスは削除済みで、再生できない)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('mcp_trusted_clients');
        Schema::dropIfExists('mcp_trusted_destinations');
        Schema::dropIfExists('mcp_trust_request_links');
    }

    public function down(): void
    {
        // 戻せない(旧イベントのクラスと表の定義の元になったProjectorは削除済み)。
    }
};
