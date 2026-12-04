# test-speed-and-migration-cleanup(バックエンドのテストを速くし、個別の移行コマンドを削除する)

ステータス: 完了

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
### A(並列実行・完了)
- 採用: `brianium/paratest ^7.20`(`require-dev` に追加、composer.lock 更新。paratest 7.20 は `phpunit/phpunit ^12.5.14 || ^13.0.5` に対応)。CI の `tests` ジョブを `php artisan test --parallel --processes=$(nproc)` に変更(`ubuntu-latest` は 4 コア)。`migrate-mysql` ジョブは変更なし。`backend/CLAUDE.md` のテストの節に並列の実行方法を追記。
- 所要時間(`DB_DATABASE=:memory:`、4 プロセス): 最終状態(A と B の変更を両方含むライブのワークツリー)の並列は実時間 2 分 39 秒(paratest 計測 159 秒)、2656 件・assertions 11442・終了コード 0・全件成功。並列なしとの比較は、同じ環境で HEAD(B の変更前・2707 件)を並列と並列なしで計測: 並列 実時間 3 分 28 秒(paratest 計測 207 秒)、並列なし `php vendor/bin/phpunit --no-progress` 実時間 10 分 21 秒(phpunit 計測 620 秒)。いずれも全件成功。B の項の並列なし(削除後・2656 件)は phpunit 計測 546 秒。
- 並列で直したテスト: 並列でだけ失敗するテストは観測されなかった(並列の全件実行を 4 回行い、いずれも全件成功)。予防として `tests/TestCase.php` の `setUp` で、`TEST_TOKEN`(ParaTest のワーカー識別子)がある場合に file キャッシュの保存先を `storage/framework/cache/testing-<token>` へ分けた。対象は、読み取り再構築の心拍を `Cache::store('file')` に置くため、ワーカー間で共有されていたテスト(`ReadModelRebuildRunServiceTest`・`BlockDuringReadModelRebuildTest` など)。`Storage::fake` は全て使われており、固定名の一時ファイルは無い。
- 失敗の表示: 一時的な失敗テストで、並列実行の終了コードが 1 になり失敗内容が JSON で表示されることを確認(一時テストは削除済み)。

### B(完了)
- 基準(削除前): `cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress` = 2707 件・assertions 12286・終了コード0・警告0。phpunit の実行時間 714 秒(実時間 11 分 54 秒)。
- 削除後: 2656 件・assertions 11442・終了コード0・警告0。phpunit の実行時間 546 秒(実時間 9 分 6 秒)。件数の内訳: 2707 − 削除した単独コマンドのテスト 82 件 − 複合シナリオの旧コマンド拒否のテスト 1 件 + 移した規則のテスト 32 件 = 2656。
- 削除したもの(本体): 個別の7コマンドのクラス(`BackfillGrantRules`・`BackfillSpecialLeaveTypes`・`BackfillWorkflowDraftedBackOfficeSettings`・`FixCalendarBulkOperationTargetIds`・`FixRebuildDeterminism`・`FixUserSettingsAtReplay`・`RenameBooleanEventProperties`)、`RebuildDeterminismMigrator`。
- 削除したもの(単独の migrate() と、そのためだけの補助): Grant・SpecialLeave・WorkflowDrafted・Boolean・CalendarBulk・UserSettings の各 `migrate()`。基底の `createBackup`・`backupPrefix`・`backupTable`・`writer` の依存、CalendarBulk の `forgetBackup`・`summarize`・`otherChangedTables`・`assertNoSnapshots`、UserSettings の `verify`・`summarize`・`assertNoSnapshots`・`createBackup`、Boolean の `createBackup`・`assertMatchesBackup`・`backupTable`、Drafted の `verify`。`ReleaseMigrator` が呼ぶ段の口は残した。
- 検出器6つの `COMMAND` 定数を `RebuildBlockers::RELEASE_COMMAND`(`events:migrate-release`)へ置換(`commandName()` の戻り値も同じ)。`ReadModelRebuildRunService` の旧7定数を削除し、`MAINTENANCE_COMMANDS` は `read-models:rebuild` と `events:migrate-release` のみ。`routes/console.php`・`backend/CLAUDE.md` の案内を更新。
- 残したもの: `ReleaseMigrator`・`ReleaseReadModelChanges`・段の口・検出器6つ・`RebuildBlockers`・`StoredEventBackfillMigrator`(基底)・`StoredEventCorrectionCommand`(data-correction の汎用基底。テストから参照あり)・`events:backfill-attendance-backoffice-tasks`(7件の対象外)。
- 移したテスト(規則の判定を、リリース移行の経路で確かめる Feature テストへ。DB を使うため Unit ではなく Feature にした。全再生・全表のハッシュは移さず、複合シナリオに任せた): `tests/Feature/EventSourcing/ReleaseUserSettingsRulesTest.php` 10件(利用者設定の補正の判定)・`ReleaseCalendarBulkRulesTest.php` 4件(一括操作の対象IDの対応)・`ReleaseGrantRulesTest.php` 7件(付与ルールの期待値・番号の振り直し・中止)・`ReleaseSpecialLeaveTypeRulesTest.php` 3件(種別の参照の読み替え・孤児の参照での中止)・`ReleaseWorkflowDraftedRulesTest.php` 5件(申請時点の設定の判定・中止)・`ReleaseBooleanPropertyRulesTest.php` 3件(変換表と文書の一致・旧キーと新キーが両方ある行・補えない行での中止)。
- 削除したテストのうち移していないもの(50件): 試し実行・本実行・2回目・失敗時の全戻し・snapshots の拒否・削除の補正ログの拒否・作り直しの拒否など、単独コマンドの操作に対応するもの。これらはリリース移行の複合シナリオ(`ReleaseCompositeScenarioTest` 10件・`ReleaseMigrationTest` 5件)と `CorrectionPendingMaintenanceTest` が、段ごとの結果と中止を確かめる。移していない確認: (a) 段の順序を入れ替えても同じ最終状態になることを確かめる2件(特別休暇と付与ルールの順序)は、リリース移行が常に固定の順序で1回に行うため、経路として存在しない(報告事項)。(b) 「付与ルールの保留を残したまま種別を移す」中間状態の1件も同じ理由で経路として存在しない。
- 旧コマンドの `admin_command_runs` の `running` 記録の確認: 3.15 の (e) と S0 に記載(`queued`・`running` が 0 件であること)。
- docs: docs/27 の 3.7〜3.14 の冒頭に「個別のコマンドは削除済み(履歴として残す)」の案内を付け、本文の個別コマンド名を `events:migrate-release` に揃えた(約22件)。3.15 の個別コマンドの行を削除済みの説明に変更。docs/17(4件)・docs/09(1件)も同様。docs/changesets の過去の spec は変更しない。
- `events:export-history-types --check`: 最新(終了コード0)。

### 結果と C・D の判断(2026-12-04)
- GitHub の実行時間(コミット f9d25315): Backend Tests **275 秒**(以前の失敗していた実行は 945〜1,170 秒、main は約 350 秒)、Frontend Build 368 秒。`tests`・`migrate-mysql`・`build` すべて success(警告なし・終了コード0)。ローカルの並列の全件は 2656 件・約 2 分 50 秒、並列なしは約 9 分(削除前は約 12 分)。
- 受け入れ条件(Backend Tests 6 分以内)を A(並列実行)と B(削除)だけで満たしたため、**C(作り直しの比較の高速化・プロファイル)と D(遅いテストの分離)は行わない**(spec の方針どおり、届けば行わない)。C の候補(表の定義の調査のキャッシュなど)は、並列なしの実行時間が再び問題になったときの候補として `docs/changesets/candidates-20261204.md` に記録する。
