<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 端末の疎通確認(heartbeat)の状態を `devices` から分離する(docs/changesets/20261204-release-migration-rehearsal-fixes 論点2)。
 *
 * `last_seen_at`・`app_version` は端末アプリの疎通確認(POST /devices/heartbeat)がイベントを経由せず直接書く
 * 稼働状況の観測値で、Projectorが作る ReadModel(`devices`)ではない。`devices` に置くと作り直しで消えて、
 * 最終通信の警告が全端末に一斉に出てしまうため、`device_heartbeats` へ分ける。
 *
 * 列の移動のみを行う(値の補正はしない)。既存の値は `insert ... select` で写してから `devices` の2列を削除する。
 * `device_heartbeats` は Projector が書かないため、作り直しの対象(ReadModelTableLister)に入らない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_heartbeats', function (Blueprint $table) {
            // 外部キーにしない: 作り直しの間は devices を空にするため、カスケードで疎通確認の行が消えてしまう。
            $table->uuid('device_id')->primary();
            $table->dateTime('last_seen_at')->nullable();
            $table->string('app_version')->nullable();
            $table->timestamps();
        });

        DB::table('device_heartbeats')->insertUsing(
            ['device_id', 'last_seen_at', 'app_version'],
            DB::table('devices')
                ->select('id', 'last_seen_at', 'app_version')
                ->whereNotNull('last_seen_at')
                ->orWhereNotNull('app_version'),
        );

        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['app_version', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('app_version')->nullable();
            $table->dateTime('last_seen_at')->nullable();
        });

        foreach (DB::table('device_heartbeats')->get() as $heartbeat) {
            DB::table('devices')->where('id', $heartbeat->device_id)->update([
                'app_version' => $heartbeat->app_version,
                'last_seen_at' => $heartbeat->last_seen_at,
            ]);
        }

        Schema::dropIfExists('device_heartbeats');
    }
};
