<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 休暇申請(有給・特別休暇・代休)の日の子テーブル。期間・複数日の1つの申請は日ごとに1行を持つ
 * (申請の行の target_date は日の一覧の最初の日。日での絞り込み・取得日数の集計はこの子テーブルで行う)。
 *
 * 各休暇申請のProjector(PaidLeaveRequestProjector・SpecialLeaveRequestProjector・CompensatoryLeaveRequestProjector)が
 * 申請のイベント(`days()`)から作る派生データ(再生成可能)。外部キーは付けない(作り直しは外部キーの検査を切って
 * 全表を空にして再生するため、親の行の有無に依存させない)。索引名は64文字の制限を超えないよう明示する。
 * 既存の申請の行は`read-models:rebuild`で子テーブルが作られる(マイグレーションではデータを作らない)。
 */
return new class extends Migration
{
    private const TABLES = [
        'paid_leave_request_days' => 'plr_days',
        'special_leave_request_days' => 'slr_days',
        'compensatory_leave_request_days' => 'clr_days',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name => $abbr) {
            Schema::create($name, function (Blueprint $table) use ($abbr) {
                $table->bigIncrements('id');
                $table->uuid('request_id');
                $table->date('work_date');

                $table->unique(['request_id', 'work_date'], "{$abbr}_request_date_unique");
                $table->index('work_date', "{$abbr}_work_date_index");
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $name) {
            Schema::dropIfExists($name);
        }
    }
};
