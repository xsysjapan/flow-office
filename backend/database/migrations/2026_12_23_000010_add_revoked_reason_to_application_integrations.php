<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 連携の停止の理由を行に持つ(docs/16-database-schema.md。changesets/20261223-integration-revocation-sync 決定6・7')。
 * IntegrationProjectorが`status`と同時に設定する(イベントから作り直せる)。旧イベント由来の停止はnull。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_integrations', function (Blueprint $table) {
            $table->string('revoked_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('application_integrations', function (Blueprint $table) {
            $table->dropColumn('revoked_reason');
        });
    }
};
