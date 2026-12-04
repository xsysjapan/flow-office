# test-speed-and-migration-cleanup(バックエンドのテストを速くし、個別の移行コマンドを削除する)

ステータス: 実装中

## 変更要望と決定(ユーザーの回答 2026-12-04)
- 「テストにかかる時間が長すぎる」。main は GitHub で約 350 秒だったが、このブランチは約 950〜1,170 秒(ローカルの全件で約 770 秒)。`Feature/EventSourcing`(約 190 件)が 677 秒で全体の 61%。対策 A(並列実行)・B(一回限りの移行コードとテストの削除)・C(作り直しの比較を速くする)・D(遅いテストを分ける)を**すべて対応する**。
- B の削除は**今すぐ**行う(ユーザーの回答。通常の「未配備の移行コマンドは消さない」規則への、ユーザー自身の明示的な例外)。ただし本番のリリース移行が使う実装は消さない(下記)。

## 現状(測定)
- 通常のテストは 1 件 0.1 秒前後。遅いのは作り直し(`ReadModelRebuilder`)・移行の実行を伴うテストで、1 件 1.5〜12 秒。`UserSettingsAtReplayCorrectionTest` 127 秒・`CorrectionPendingMaintenanceTest` 84 秒・`BooleanPropertyRenameScenarioTest` 64 秒・`WorkflowDraftedBackOfficeSettingsCommandTest` 62 秒・`GrantRuleBackfillCommandTest` 60 秒・`DevSeedersEventSourcedTest` 49 秒・`ReadModelRebuildCommandTest` 49 秒など。ローカルで `ReleaseCompositeScenarioTest` は 11 件 27 秒、`ReadModelRebuilderTest` は 7 件 13 秒。
- 遅い原因の見立て: 試し実行・本実行・作り直しの確認のたびに、全 ReadModel 表の内容のハッシュ(`ReadModelFingerprinter`)と全イベントの再生を繰り返す。表の定義(外部キー・主キー・列の型)の調査が表ごと・呼び出しごとに繰り返されている可能性(**未確認。プロファイルで特定する**)。
- テストファイルは main の 258 → 308(+50)。

## 方針

### A. GitHub のテストを並列実行にする
- `.github/workflows/tests.yml` の `tests` ジョブを `php artisan test --parallel`(ParaTest。`brianium/paratest` が無ければ `require-dev` に追加)で実行する。SQLite のメモリ DB は、プロセスごとに別なので衝突しない。プロセス数は `--processes=` で CI のコア数に合わせる(`nproc`)。終了コード・失敗の表示は今のままであること。
- 並列で壊れるテスト(共有ファイル・固定のポート・順序依存・`/tmp` の固定名・同じ固定の uuid5 を DB 外のキャッシュに入れるもの)があれば直す。`CACHE_STORE=array` はプロセスごと。
- ローカルの `composer test`(または phpunit 直接)の既定は変えない(並列は CI と、必要なときの `--parallel`)。docs(backend/CLAUDE.md のテストの実行の節)に並列の実行方法を足す。

### B. 一回限りの移行コマンドとテストの削除(今すぐ)
- 削除する: 個別の7コマンド(`events:rename-boolean-properties`・`events:fix-user-settings-at-replay`・`events:fix-calendar-bulk-operation-target-ids`・`events:fix-rebuild-determinism`・`events:backfill-grant-rules`・`events:backfill-workflow-drafted-backoffice-settings`・`events:backfill-special-leave-types`)の Command クラスと、**その単独実行のテスト**(`*CommandTest`・`BooleanPropertyRenameScenarioTest`・`UserSettingsAtReplayCorrectionTest`・`CalendarBulkOperationTargetIdScenarioTest`・`GrantRuleBackfillCommandTest`・`WorkflowDraftedBackOfficeSettingsCommandTest`・`SpecialLeaveTypeBackfillCommandTest` など。実コードで特定する)。`ReadModelRebuildRunService` の `MAINTENANCE_COMMANDS`・`AdminCommandTest` の一覧・docs/27 の個別コマンドの記述も直す。
- **残す(本番のリリース移行 `events:migrate-release` が内部で使う)**: `ReleaseMigrator`・`ReleaseReadModelChanges`・各 Migrator の**段ごとの口**(plan・rewrite・verify。リリース移行が呼ぶもの)・検出器6つ・`RebuildBlockers`・`StoredEventBackfillMigrator`・`ReadModelOrphans` ほか、`ReleaseMigrationTest`・`ReleaseCompositeScenarioTest`・`ReleaseReadModelChangesTest`・検出器・`CorrectionPendingMaintenanceTest` などの、リリース移行を通すテスト。各 Migrator の単独の `migrate()`(個別コマンド用)で、リリース移行から呼ばれないものは削除する(呼ばれているかを実コードで確認する。迷えば残す)。
- 削除によって、リリース移行が通るテスト(複合シナリオ)が各段の書き換え・検証を引き続き網羅していることを確認する。網羅が落ちる段があれば、複合シナリオにケースを足してから削除する。
- 個別のテストが守っていた「各段の業務ルール」(例: 旧項目名の変換の規則)は、`BooleanPropertyConverter` など、リリース移行が使う単位のテストが別にあるか確認し、無ければ単体テストを残す(Unit)。
- 本番の移行(リリース)が済んだ後に、残りのリリース移行の実装・テスト・検出器を削除する(別の作業。docs/27 に書く)。

### C. 作り直しの比較を速くする
1. プロファイル: `ReleaseCompositeScenarioTest`・`ReadModelRebuilderTest`・`DevSeedersEventSourcedTest` の1件を、Xdebug/SPX が無ければ `microtime` の計測(一時)で、ハッシュ取得・表の定義の調査・イベントの再生・表の削除/挿入のどれが支配的かを測る。結果を spec の実装結果に書く。
2. 支配的な部分を直す(推定の候補: 表の定義の調査(`Schema::getForeignKeys`・`getIndexes`・`getColumns`)をプロセス内でキャッシュする、`ReadModelFingerprinter` の `contentIndexes` の再利用、テストで比べる表を絞る引数、ReadModel 表のうちデータの無い表を飛ばす)。**挙動(ハッシュの値・検証の結果)は変えない**。変更の前後で、既存のテストが通ること。
3. 目標: `Feature/EventSourcing` を 677 秒から半分以下に(Bの削除を含めて、全件で GitHub 約 5〜6 分以内を目安。並列実行なしの単体で測る)。

### D. 遅いテストを分ける
- A と B と C の後に、なお全体が 8 分を超えるなら、遅いテスト(作り直しを実際に流す)に `#[Group('slow')]` を付け、PR の通常の実行では並列で全件を流す(分けない)。分けるのは、A〜C で目標に届かない場合だけ。届けば D は行わない(複雑さを増やさないため)。結果を実装結果に書く。

## 受け入れ条件
- GitHub の Backend Tests が success(警告ゼロ・終了コード0)で、所要時間が main の約 350 秒に近づく(目標: 6 分以内。A〜C で届かなければ D)。
- リリース移行(`events:migrate-release`)の挙動・出力・テストは変わらない。
- backend 全件が failed 0・警告0。

## 対象外
- リリース移行の実装そのものの削除(本番の移行の後)

## ドキュメントへの影響
- docs/27(個別コマンドの記述の削除と、リリース移行の後の削除の予定)、backend/CLAUDE.md(並列実行)

## 検証方法
- backend: `php artisan test --parallel`(終了コード0)と、並列なしの全件。GitHub の実行時間を確認する。

## 実装結果
未着手
