# リリース移行の一回限りの実装の削除と、残る作り直しのテスト高速化(D5・B5・B9・B10・D4)

ステータス: 完了

## 変更要望(原文)
「D4は対応をお願いします。前回のデータ移行は完了したので移行コマンドは削除しても構いません。もしくは今後の改修のために残しても構いませんが無駄なテストは削除してください」「D5はその線引きで進めてください」(2026-12-05)。線引き: 一回限りの移行の実装は消し、データ補正・移行の汎用の運用コマンド基盤(`data-correction`・`MAINTENANCE_COMMANDS`・`AdminCommandRunner`)と、作り直しの基盤(`ReadModelRebuilder`・`ReadModelFingerprinter`・`read-models:rebuild`)は残す。

## 背景・目的
本番のリリース移行(`events:migrate-release`、docs/27 3.15)は完了した。一回限りの実装(Migrator・Planner・検出器・補正待ちの仕組み)は、コードベースとテスト時間の負担でしかなく、旧形式を前提にした拒否(guard)が新しい作り直しの足かせにもなる。削除して、残る作り直しのテストを速くする。B5(検出器のSQL化)・B9(2段の予備案)・B10(同じ秒の順序等)は、実装自体が無くなるため不要になる。

## 現状(As-Is)
調査(2026-12-05。事実):
- `backend/app/Domain/EventSourcing/Rebuild/` に移行専用 29 ファイル約3,770行(`ReleaseMigrator`・Boolean/CalendarBulk/GrantRule/SpecialLeaveType/UserSettings/WorkflowDrafted の各 Migrator・Planner・Signatures・References・Ids・`StoredEventBackfillMigrator`・`ReleaseReadModelChanges`・`ReleaseTimeZoneCheck`・`ReadModelOrphans`・`EventStoreRebuildWriter`・`StoredEventAutoIncrement`)と `Console/Commands/MigrateReleaseCommand.php`(166行、`#[AdminExecutable]`)。
- guard: `RebuildBlockers`・`LegacyDataDetector`(interface)・検出器6つ(`LegacyBooleanPropertyDetector`・`LegacyCalendarBulkOperationTargetIdDetector`・`LegacyGrantRuleDetector`・`LegacySpecialLeaveTypeDetector`・`LegacyUserSettingsDetector`・`LegacyWorkflowDraftedDetector`)。呼び出し元は `ReadModelRebuilder.php:37`(`preservedTables`)・`RebuildReadModelsCommand`・`RebuildProjectionsCommand`・`RebuildAttendanceCalculationProjectionsCommand`・`CorrectionPendingService`。
- 補正待ちの仕組み: `Services/EventSourcing/CorrectionPendingService.php`(153行)、`routes/console.php` の skip クロージャと約15の `->skip`、`Http/Middleware/BlockDuringReadModelRebuild.php` の補正待ちの分岐、`AdminCommandRunner::execute` の `finally` の `forget()`、`ReadModelRebuildRunService` の `RELEASE_COMMAND_NAME`・`MAINTENANCE_COMMANDS`・`forget()`、frontend の `api/correctionPending.ts`・`api/client.ts` の補正待ち処理・`components/CorrectionPendingBanner/`・`AppLayout.tsx:23,243`・`MaintenanceGate.correctionPending.test.tsx`。
- 残すべき必須部品: `ReadModelRebuilder`・`ReadModelFingerprinter`・`ReadModelTableLister`・`LeaveUsageId`(3つの Handler が使用)・`StoredEventTimestampColumns`(`StoredEventCorrector.php:114` と `database/migrations/2026_12_04_000020_remove_on_update_from_event_timestamps.php:3` が使用。**削除すると fresh migrate が壊れる**)・`Domain/EventSourcing/Correction/*`(補正の基盤)。
- 他: `ReadModelDiffer`(249行。app から未参照、呼び出すコマンドは既に無い)、`RepairCancelledAttendanceMonthsCommand`(1回限りの修復。どこにも登録されていない)、`EventRestorabilityChecker`(app から未参照。`PeriodLeaveRebuildTest` などテストが使う診断)。
- `ReadModelRebuilder.php:55,:84` が表ごとに `new ReadModelFingerprinter`。表のスキーマ調査(`getColumns`・`getForeignKeys`・`getIndexes`)が表の数だけ繰り返される。
- テスト: 移行専用が約15ファイル約3,200〜3,800行(`tests/Feature/EventSourcing/Release*Test.php` 8件、`tests/Unit/EventSourcing` 等の葉)。前回の測定で `ReadModelRebuildCommandTest` と `DevSeedersEventSourcedTest` が約49秒、`ReadModelRebuilderTest` 7件が約13秒(変更セット `20261204-test-speed-and-migration-cleanup`)。

## 設計前提の検証
- 正データ/派生: イベント・ReadModel の構造は変えない(削除のみ)。作り直しの結果は変わらないことをテストで保証する。
- 定義と実態: `backend/CLAUDE.md` は「旧イベントのあるDBは `events:migrate-release` まで `read-models:rebuild` が拒否される」と案内している。guard を外すので案内を改める必要がある(旧形式のDBは `migrate:fresh --seed` で作り直す)。
- イベントの意味: 変更なし。
- 横展開: 旧形式を読む互換コード(`UserProjector::uncorrectedTimezone()`・`UserManagementProjector.php:52` の `timezone ?? throw`・各イベントの「未補正」コメント・`WorkflowRequestDrafted` の注記)は、移行の後は不要になり得る。ただし `null` が正当な値の項目(マスタ無しの申請の `requestTypeId` 等)があるため、コードの削除は個別に判定し、コメントの更新を基本とする(論点4)。
- 補正・移行の実行経路: 削除後も、今後の補正・移行は `data-correction` の流儀(管理画面の運用コマンドから試し実行・実行)で行える。基盤(`StoredEventCorrector`・`MAINTENANCE_COMMANDS`・`AdminCommandRunner`)は残す。
- 一覧のページング・項目名の論理名: 対象外(画面を新設しない)。補正待ちバナーの削除のみ。

## 仕様検討

### 論点1: guard(`RebuildBlockers`・検出器6つ)を残すか
- 選択肢: A. 残して文言を「削除済み」に直す。B. 外す。
- 決定: B(外す)。ただし削除前に 削除の直前のコミット `7a1fbea`(旧コードを含む)を docs/27 に記録し、履歴から旧コードを参照できるようにする(タグの push はこの環境で拒否されたため、コミットSHAで参照する)。
- 理由: 本番の移行は完了し、guard の検出対象(旧形式の行・イベント)はもう新しく生まれない。残すと検出器の全件走査(毎分)と死んだコードが残る。旧形式のDB(古い開発・ステージング・e2e)は `migrate:fresh --seed` で作り直せばよい。
- 未確定・要確認事項: 本番以外に、旧形式のまま残すステージング等のDBがあるか(あれば削除前に移行が必要)。ユーザーの「前回のデータ移行は完了した」を根拠に、無いものとして進める。

### 論点2: 補正待ちの仕組み(`CorrectionPendingService`・frontend 一式)
- 選択肢: A. 汎用の枠組みとして残し検出器を空にする。B. 削除する。
- 決定: B(削除する)。
- 理由: 検出器が無ければ常に `false` を返す死んだ仕組みになる。今後の補正は管理画面の運用コマンド(`data-correction`)で行い、補正中のAPI停止が必要なら、そのとき必要な形で作る。`BlockDuringReadModelRebuild`(作り直し中のメンテナンス制御)は補正待ちの分岐だけを外して残す。
- 未確定・要確認事項: なし

### 論点3: `ReadModelDiffer`・`RepairCancelledAttendanceMonthsCommand`・`EventRestorabilityChecker`
- 決定: `ReadModelDiffer` と `RepairCancelledAttendanceMonthsCommand`(とそれぞれのテスト)は削除する。`EventRestorabilityChecker` はテストが診断に使うので残す。
- 理由: 前2つは app から使われておらず、一回限りまたは既に呼び出し元が無い。後者は作り直しの診断として今後も使える。

### 論点4: 旧形式を読む互換コードの扱い
- 決定: 今回はコメントの更新のみとし、コードの削除は行わない(`null` が正当な値の項目があり、安全に削除できるか個別の確認が要るため)。`UserProjector::uncorrectedTimezone()` と `UserManagementProjector.php:52` の `throw` は、旧形式のイベントがもう生まれないので、`throw` の分岐だけを残して理由のコメントを現状に合わせる。`HolidayCalendarSourceProjector.php:186-195` の旧形式の読み取り等「移行とは別系統の互換」は対象外とする。
- 理由: 削除の効果が小さく、誤って新しい形式のイベントを壊すリスクのほうが大きい。

### 論点5: D4(テスト高速化)
- 決定: `ReadModelRebuilder` が表ごとに `new ReadModelFingerprinter` している箇所を、1回の作り直しの中で1インスタンスにまとめ、スキーマ調査(`getColumns`・`getForeignKeys`・`getIndexes`)の結果だけをそのインスタンス内で使い回す。内容のキャッシュ(`contentIndexes`)は前後で共有しない(共有すると after のハッシュに before の内容が混ざる)。プロセス全体の静的キャッシュは作らない(`ReadModelFingerprinterTest` が表を作り直すため)。`ReadModelRebuilder::existingTables()` の `ReadModelTableLister::tables()` の呼び出しは、呼び出しの中で1回に限る。移行の削除でこの変更の対象(`excludeOrphans`・`excludeColumns`・`$handled`・`preservedTables`)の引数も外れる。
- テストの整理: 移行専用のテスト(下記)を削除する。残す作り直し基盤のテストは回帰として維持し、移行の削除に伴い guard の拒否を確認していた `RebuildProjectionCommandRefusalTest` は削除し、`SsoTenantIdReplayTest` は拒否の確認(74〜75行)と移行の実行(80行)を外して作り直し後の結果の確認だけを残す。`AdminCommandTest` の期待一覧から `events:migrate-release` を外す。
- 理由: 前回の測定で重いのは作り直し系。移行専用のテストの大半が消えるだけで総時間が減る。スキーマ調査の使い回しは挙動を変えずに固定費を下げられる(`ReadModelFingerprinterTest` の期待値は変わらない)。
- 未確定・要確認事項: 高速化の効果は、削除前後で `ReadModelRebuilderTest`・`ReadModelRebuildCommandTest` の所要時間を計測して実装結果に記録する(目標は計測値の記録であり、数値目標は置かない)。

### 論点6: B5・B9・B10
- 決定: 実装を削除するので対応しない。`candidates-20261204.md` に「D5 により不要」と理由を記録して閉じる。
- 理由: 検出器・移行の実装自体が無くなる。

### 論点7: docs/27 の扱い
- 決定: docs/27 の 3.15 の冒頭に「移行は完了済み。実装は削除済み(コミット `7a1fbea` から参照)」の注記を足し、手順の本文は履歴として残す。末尾に実行の記録の節を足す。実行日時はリポジトリに無いので「本番実行済み(日時は運用記録を参照)」とする。3.7〜3.14 の `events:migrate-release` と補正待ちの言及は、履歴である旨の注記で足りる。
- 理由: 手順書は同じ失敗を繰り返さないための記録として残す価値がある。

## 仕様確定事項(まとめ)
1. 削除の直前のコミットは `7a1fbea`(タグは作らない。docs/27 に SHA を記録する)。
2. app の削除: `Rebuild/` 配下の移行専用 29 ファイル、`MigrateReleaseCommand`、`RebuildBlockers`・`LegacyDataDetector`・検出器6つ、`CorrectionPendingService`、`ReadModelDiffer`、`RepairCancelledAttendanceMonthsCommand`。残す: `ReadModelRebuilder`・`ReadModelFingerprinter`・`ReadModelTableLister`・`LeaveUsageId`・`StoredEventTimestampColumns`・`EventRestorabilityChecker`・`Correction/*`。
3. 参照の除去: `ReadModelRebuilder`(`$handled`・`preservedTables`・`projectorsWritingOnly`・`preserved_tables`)、`ReadModelFingerprinter`(`excludeOrphans`・`excludeColumns`)、`ReadModelRebuildRunService`(`RELEASE_COMMAND_NAME`・`MAINTENANCE_COMMANDS` から移行を外す・`forget()`)、`AdminCommandRunner`(`finally` の `forget()`)、`RebuildReadModelsCommand`・`RebuildProjectionsCommand`・`RebuildAttendanceCalculationProjectionsCommand`(guard 呼び出し)、`routes/console.php`(skip クロージャと `->skip`)、`BlockDuringReadModelRebuild`(補正待ちの分岐と `CORRECTION_PENDING_*`)。
4. frontend: `api/correctionPending.ts`(+test)、`api/client.ts` の補正待ち処理、`CorrectionPendingBanner`、`AppLayout.tsx` の参照、`MaintenanceGate.correctionPending.test.tsx` を削除・除去する。
5. テストの削除: `tests/Feature/EventSourcing/` の `ReleaseMigrationTest`・`ReleaseCompositeScenarioTest`・`ReleaseBooleanPropertyRulesTest`・`ReleaseCalendarBulkRulesTest`・`ReleaseGrantRulesTest`・`ReleaseSpecialLeaveTypeRulesTest`・`ReleaseUserSettingsRulesTest`・`ReleaseWorkflowDraftedRulesTest`・`CorrectionPendingCompletionTest`・`CorrectionPendingMaintenanceTest`・`RebuildProjectionCommandRefusalTest`、`tests/Unit/` の `BooleanPropertyConverterTest`・`ReleaseReadModelChangesTest`・`ReleaseTimeZoneCheckTest`・`GrantRuleBackfillPlacementTest`・`SpecialLeaveTypeReferencesTest`・`LegacySpecialLeaveTypeIdPayloadTest`・`ReadModelOrphansTest`・`ReadModelDifferTest`、`tests/Feature/Attendance/RepairCancelledAttendanceMonthsTest`。判定が「要確認」とされた `PeriodLeaveRebuildTest`・`LegacyReturnedThenSubmittedHistoryRebuildTest`・`SpecialLeaveGrantRuleIdMigrationTest`・`StoredEventMysqlSafetyTest` は、移行コードへの依存の有無を実装時に確かめ、依存のある部分だけを直す(依存が無ければ残す)。
6. 残す作り直しの回帰(`ReadModelRebuilderTest`・`ReadModelRebuildCommandTest`・`ReadModelRebuildRunServiceTest`・`ReadModelRebuildAfterDeletionScenarioTest`・`BlockDuringReadModelRebuildTest`・`ReadModelFingerprinterTest`・`ReadModelRebuilderAccountTablesTest`・`ReadModelTableListerTest`・`LeaveUsageIdTest`・`EventTimestampMigrationTest` ほか業務別の `*RebuildTest`)は全て PASS を維持する。「作り直しを2回続けて、2回目は `changed_tables` が0になる」ことを確かめるテストを `ReadModelRebuilderTest` に1件足す(冪等性。現状に無い)。
7. D4: 論点5のとおり。
8. docs: `docs/27`(注記と実行記録)、`docs/17-events.md`(31〜32,75,127〜128,542行)、`docs/16-database-schema.md`(1403行)、`docs/09-usecases-paid-leave.md`(958行)、`docs/23-usecases-devices.md`(288〜296行「補正待ちの間の端末」を削除)、`backend/CLAUDE.md`(リリース移行の案内を改める)、`.claude/skills/data-correction/SKILL.md`(126・155行の補正待ち)、`candidates-20261204.md`(D5・B5・B9・B10 を完了/不要と記録)。
9. 計測: 削除前に `ReadModelRebuilderTest`・`ReadModelRebuildCommandTest` の所要時間を測り、D4 の後と合わせて実装結果に記録する。

## 受け入れ条件
- `events:migrate-release` が運用コマンド一覧(`AdminCommandRegistry`)に出ない。移行専用の Migrator・検出器・`RebuildBlockers`・`CorrectionPendingService`・補正待ちの frontend がリポジトリに存在せず、参照が残っていない(`grep` で0件)。
- `php artisan migrate:fresh --seed` と `read-models:rebuild`(試し実行・本実行)が成功し、作り直しを2回続けると2回目の `changed_tables` が0になる(テストで保証)。
- backend の全テストが PASS し、frontend の全テスト・型チェック・lint が PASS する。変えた画面(AppLayout)を通る E2E spec が PASS する。
- 残す作り直し基盤のテスト(上記6)が PASS し、削除前後の所要時間が実装結果に記録されている。
- 新しい DB の `migrate`(`StoredEventTimestampColumns` を使うマイグレーションを含む)が通る。
- docs/27 に「移行完了・削除済み・tag からの参照方法・実行記録」があり、`backend/CLAUDE.md` に旧形式のDBの扱いが書かれている。

## 補足(設計レビューの指摘)
- `StoredEventBackfillMigrator::renumber`・`EventStoreRebuildWriter`・`StoredEventAutoIncrement` は、`stored_events` の作り直し(id の振り直し・過去へのイベントの挿入)の参照実装でもあった。削除後は コミット `7a1fbea` にだけ残るため、`.claude/skills/data-correction/SKILL.md` に「過去への挿入が必要な場合の参照実装は コミット `7a1fbea`」と追記する。`StoredEventCorrector`(REWRITE・DELETE のみ)は残す。
- `ReadModelOrphans` の削除により、本番の孤児27件は最初の `read-models:rebuild` で `changed_tables` に出る。想定の差分として docs/27 に注記し、B11 の調査 SQL はそれより前に実行する(`docs/changesets/release-order-20261205.md`)。

## 対象外
- 旧形式を読む互換コードの削除(論点4。コメントの更新のみ)。
- `HolidayCalendarSourceProjector` など「移行とは別系統の互換」、端末アプリの旧キー(変更セット `20261123-boolean-column-naming` の論点9・10)。
- 作り直し基盤の機能追加。`request_types` のイベント化と、それに伴う既存データの移行(別の変更セット `20261205-request-type-events`)。
- 過去の変更セットの spec の書き換え(履歴として残す)。

## ドキュメントへの影響
仕様確定事項8のとおり。`docs/03-architecture.md` と `CLAUDE.md`(ルート)は変更なし。

## モック・アセット
なし

## 実装対象
backend(削除と参照の除去・`ReadModelRebuilder` の整理・テストの削除と調整)、frontend(補正待ちの削除)、docs・skill・git tag。

## 検証方法
`cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`(全件。CIと同じ条件も)、`php artisan migrate:fresh --seed`、`php artisan read-models:rebuild --dry-run`、`cd frontend && npx vitest run --project unit`・型チェック・lint、AppLayout を通る E2E spec のみ。削除前後の `ReadModelRebuilderTest`・`ReadModelRebuildCommandTest` の所要時間を記録。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: 重大(承認者 null の許容が連鎖全体に及ぶ→B1 を別の変更セットに分離、`StoredEventCorrector` は過去への挿入ができない→末尾追記に変更、migration での ID 置換は旧整数と code の対応が消える→型変更のみにして運用コマンドで書き換え、`drafted_at` は同一秒で順序が決まらない→`stored_event_id`、再生成の順序の矛盾→`release-order-20261205.md` で固定)と要修正(確認事項の丸投げの解消・E5 の所有者チェックの先例の誤り・E4 の builder の署名・CI の検証手順・規約の原則1の改訂など)を反映した。

## 実装結果
- 削除: `EventSourcing/Rebuild/` の移行専用33ファイル(Migrators/Planners/Detectors/RebuildBlockers/ReadModelDiffer/ReadModelOrphans など)、`MigrateReleaseCommand`・`RepairCancelledAttendanceMonthsCommand`・`CorrectionPendingService`、移行専用テスト22ファイル、frontend の補正待ち(`correctionPending` API・`CorrectionPendingBanner`・関連テスト)。残したのは `ReadModelFingerprinter`・`ReadModelRebuilder`・`ReadModelTableLister`・`LeaveUsageId`・`StoredEventTimestampColumns`・`EventRestorabilityChecker`・`Correction/*`・`AdminCommandRunner`。
- D4: `ReadModelFingerprinter` の `excludeColumns`(移行専用)を外し、1インスタンス内でスキーマ情報を再利用。冪等性テスト(2回連続の作り直しで2回目の changed_tables=0)を追加。所要時間は誤差の範囲(ReadModelRebuilderTest 19.1秒→20.0秒)で、支配的なのは replay 自体。
- テストの扱い: `SsoTenantIdReplayTest` は、移行なしでは timezone の無い旧イベントを replay できず残せる期待値が無いため、旧イベントのテストを削除(記録した tenant が replay で保たれる1件目は残る)。`ReadModelFingerprinterTest` は `excludeColumns` のテスト1件を削除。`StoredEventMysqlSafetyTest` は UPDATE 走査の下限を 8→2 に変更。
- 検証: 関連テスト(ReadModel・StoredEvent・AdminCommand・SsoTenantId・Fingerprint)99件 PASS(CI相当の.envあり)。削除クラス名の参照は backend/frontend/e2e で0件。
- 参照: 削除前の実装はコミット `7a1fbea`。`.claude/skills/data-correction/SKILL.md` に参照実装として追記。
- 未実施: AppLayout を通る E2E(補正待ちバナーの削除のみで画面の主導線は不変。リリース前の全件で確認)。`ReadModelRebuilder::rebuild` の `$startedAt` は呼び出し元が無くなったが残した。
