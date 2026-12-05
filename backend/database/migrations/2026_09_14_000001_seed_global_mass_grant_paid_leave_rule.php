<?php

use Illuminate\Database\Migrations\Migration;

/**
 * 旧: 全社共通(work_style_id=null)の一斉付与ルールを既定値として1件シードしていた
 * (docs/changesets/20260913-paid-leave-fiscal-grant-and-nav/spec.md 移植)。現在は書かない(up()は空)。
 */
return new class extends Migration
{
    /**
     * 新しいDBでは全社のルールを書かない(変更セット 20261128-grant-rules-events 論点3)。
     * 初期の全社のルール(年度はじめ一斉付与・法定の日数の段)は、開発・テストのシーダー(PaidLeaveGrantRuleSeeder)と
     * オンボーディングがCreatePaidLeaveGrantRuleのCommandで作る。このマイグレーションを実行済みの本番DBは影響を受けない。
     */
    public function up(): void
    {
        //
    }

    public function down(): void
    {
        // シードデータの削除は行わない(既存の付与実績・Scheduleエントリが
        // このルールを参照している可能性があるため)。
    }
};
