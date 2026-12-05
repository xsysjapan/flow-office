# CI に MySQL 5.7 のジョブを足す・孤児行の調査(D3・B11)

ステータス: 完了

## 変更要望(原文)
「代休・産休以外の残タスクを全て対応してください。」(2026-12-05)。対象: `candidates-20261204.md` の D3(MySQL 8 の環境での再確認)・B11(孤児行を作った過去の処理の特定)。調査で「D3 は CI に本番に近い 5.7 のジョブを足す、B11 は読み取り専用の調査と削除経路のテスト」と整理し、ユーザーが方針(見送りの理由の記録と D3 の CI 追加)を承認した。

## 背景・目的
- D3: 本番は MySQL 5.7.27。CI の `migrate-mysql` ジョブは `mysql:8.0` で `migrate`・`migrate:rollback`・`migrate` のスキーマだけを確かめる。5.7 の確認は手元のリハーサル(5.7.44)だけで CI に無い。
- B11: 本番ダンプのリハーサルで孤児行 27 件(休憩 8・日次計算 19)が見つかった。現行コードに孤児を作る経路は見つからず、削除経路を整える前(`5a7d2154` より前、cascade 頼り)の処理の残骸と推定したが、確認していない。

## 現状(As-Is)
調査(2026-12-05)による事実:
- D3: `.github/workflows/tests.yml:54` の `migrate-mysql` ジョブは `mysql:8.0`(スキーマのみ)。このクローンには `mysqld` が無く、5.7 は手元で実行できない。
- B11: 変更セット `20261204-release-migration-rehearsal-fixes/spec.md:17-20,72-75` が原因の推定を記録している。`5a7d2154` はこのクローンに存在しない(shallow)。孤児を作りうる削除経路は2つ: `AttendanceDayProjector.php:73-83`(子 `attendance_breaks`・`attendance_leave_segments` → 親の順に明示的に削除。日次計算・週次の配賦は各 Projector が同じイベントで消す)、`Leave/Projectors/AbstractLeaveAttendanceRateProjector.php:124-133`(`$day->delete()` だけ。子は消さず、live DB では FK の cascade に頼る)。cascade のある子表: `attendance_breaks`・`attendance_leave_segments`・`attendance_daily_calculations`・`attendance_weekly_overtime_allocations`。他の子(`*_leave_usages` 等)は cascade が無く、親の削除は FK エラーになり孤児にならない。子を書く Projector は親の存在を確かめている(`AttendanceDailyCalculationProjector`:36-38,108)。

## 設計前提の検証
- 正データ/派生: 孤児は派生データ(ReadModel)の不整合。イベント・正データには影響しない。
- 定義と実態: FK の cascade に頼る削除は、FK が無効な環境(SQLite の既定、一部のテスト)や、ReadModel の一括削除で孤児を生みうる。
- 原因の分類: 過去の処理の残骸(推定)。現行コードに経路が無いことを、テストと本番の読み取り調査で確かめる。
- 横展開: 親の削除で子が残らないことは、`attendance_days` の2つの削除経路に限らず、`ReadModelOrphans`(D5 で削除)が検出していた他の親子にも当てはまるが、孤児が見つかったのは `attendance_days` の子のみ。
- 補正・移行: 調査のみ(本変更でデータは書き換えない)。一覧のページング・項目名の論理名: 該当なし。

## 仕様検討

### 論点1: D3 — CI のジョブ
- 選択肢: A. `mysql:8.0` のテスト実行を足す。B. 本番に近い `mysql:5.7` のジョブを足す。
- 決定: B。`migrate-mysql57` ジョブ(`mysql:5.7`)を `tests.yml` に足し、`migrate`・`migrate:rollback`・`migrate` に加えて、DB 固有の挙動が出やすい `tests/Feature/EventSourcing`・`tests/Unit/EventSourcing`(作り直し・フィンガープリント)を MySQL 5.7 で実行する。
- 理由: 本番は 5.7.27。8.0 は本番の対象外。5.7 でしか出ない挙動(JSON・照合・FK)は作り直し周りに出やすい。
- ジョブ定義: `backend/phpunit.xml:28-30` が SQLite のメモリ DB を指定しているため、MySQL 用に別の設定ファイル `backend/phpunit.mysql.xml`(DB の接続先を `DB_CONNECTION=mysql`・`DB_HOST`・`DB_DATABASE` の環境変数で受ける)を足す。実行は並列なし(`php artisan test --parallel` はプロセスごとにメモリ DB だが、MySQL は1つの DB を共有するため。`./vendor/bin/phpunit -c phpunit.mysql.xml tests/Feature/EventSourcing tests/Unit/EventSourcing`)。MySQL 5.7 は本番の実測値(`explicit_defaults_for_timestamp`=0=OFF。docs/27 3.15)に合わせ、5.7 の既定のまま変更しない(実装時の訂正: 当初「ON を明示」としたが本番は OFF のため)。`RefreshDatabase` が DB を使い回す前提を、最初の実行で確かめる。実施順は `20261205-release-migration-removal` の後(対象ディレクトリの約15ファイルが先に消える)。`migrate`→`migrate:rollback`→`migrate` は、空の DB での往復(`request_types` の UUID 化 migration の `down()` を含む)が通ること。
- 未確定・要確認事項: テストを MySQL 5.7 で流すと、SQLite 前提のテストが失敗する可能性がある。最初の実行で失敗したテストは、MySQL 固有の挙動の不具合か SQLite 前提の問題かを切り分け、後者はジョブの対象から外し、除外の理由を spec(実装結果)に残す。ローカルに `mysqld` が無いため、動作確認は CI の実行結果で行う。

### 論点2: B11 — 調査の方法
- 決定: ① 読み取り専用の SQL を `assets/orphan-investigation.sql` に用意し、本番(またはその複製)でユーザーが実行する(孤児 27 件の親の uuid で `stored_events` を照合し、`attendance_day.deleted` のイベントの有無・親の `attendance_day.created` の有無・子の `created_at` と削除イベントの前後で、削除経路由来か作成前の残骸かを分類する。書き込まない)。② `AttendanceDayProjector` と `AbstractLeaveAttendanceRateProjector` の削除経路について、FK 有効・無効の両方で、親の削除後に子行が残らないことを確かめる PHPUnit を各1件足す。③ ①で「削除経路由来」が出た場合のみ、その経路の修正を別の変更セットにする。
- 理由: 調査の結果で修正の要否が決まる。①はこのクローンに本番データが無いため、実行はユーザーが行う。
- 未確定・要確認事項: ①の結果の受け取り方(ユーザーが結果を共有する)。結果が出るまでこの変更セットは「実装中」のまま、調査の結果を実装結果に記録して完了にする。

## 仕様確定事項(まとめ)
1. `.github/workflows/tests.yml` に `migrate-mysql57` ジョブ(`mysql:5.7`、`migrate`・`migrate:rollback`・`migrate` と、`tests/Feature/EventSourcing`・`tests/Unit/EventSourcing` の実行)を、既存の `migrate-mysql`(8.0)と同じ作りで足す。
2. `docs/changesets/20261205-ci-mysql57-and-orphan-investigation/assets/orphan-investigation.sql`: 読み取り専用の SQL(分類のための SELECT のみ。コメントに分類の読み方)。
3. PHPUnit: `tests/Feature/Attendance/AttendanceDayDeletionCascadeTest`(仮名。`Glob` で衝突確認): `AttendanceDayProjector` の削除イベント(`AttendanceDayDeleted`)で、`attendance_breaks`・`attendance_leave_segments`・`attendance_daily_calculations`・`attendance_weekly_overtime_allocations` が残らない(FK 有効〔SQLite の `PRAGMA foreign_keys=ON`〕・無効の両方)。`AbstractLeaveAttendanceRateProjector` の削除経路も同様。状態は Command/イベント経由で作る。
4. docs: `docs/changesets/candidates-20261204.md`(D3・B11 の結果を記録)、`docs/27-release-runbook.md`(5.7 のジョブ)。

## 受け入れ条件
- CI に MySQL 5.7 のジョブがあり、`migrate`・`migrate:rollback`・`migrate` と、対象テストが PASS する(除外したテストは理由つきで実装結果に記録)。
- 削除経路のテスト(FK 有効・無効)が PASS し、親の削除後に子が残らない。
- 孤児27件の分類結果(削除経路由来か作成前の残骸か)が実装結果に記録される。削除経路由来なら、修正の変更セットが起票される。

## 対象外
- 孤児行の削除・補正(調査のみ)。`ReadModelOrphans`(D5 で削除)。MySQL 8.0 のテスト実行。

## ドキュメントへの影響
仕様確定事項4のとおり。

## モック・アセット
- `assets/orphan-investigation.sql`(実装時に作成): 読み取り専用の調査 SQL。

## 実装対象
`.github/workflows/tests.yml`・`backend/phpunit.mysql.xml`・削除経路の PHPUnit・調査 SQL・docs。

## 検証方法
`cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress --filter=DeletionCascade`、CI の `migrate-mysql57` ジョブの結果。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: 重大(承認者 null の許容が連鎖全体に及ぶ→B1 を別の変更セットに分離、`StoredEventCorrector` は過去への挿入ができない→末尾追記に変更、migration での ID 置換は旧整数と code の対応が消える→型変更のみにして運用コマンドで書き換え、`drafted_at` は同一秒で順序が決まらない→`stored_event_id`、再生成の順序の矛盾→`release-order-20261205.md` で固定)と要修正(確認事項の丸投げの解消・E5 の所有者チェックの先例の誤り・E4 の builder の署名・CI の検証手順・規約の原則1の改訂など)を反映した。

## 実装結果
- 追加: `tests.yml` の `migrate-mysql57` ジョブ(`mysql:5.7`。migrate→rollback→migrate、続けて `phpunit.mysql.xml` で EventSourcing の2ディレクトリ)、`backend/phpunit.mysql.xml`(接続先は環境変数。`DB_DATABASE` の DB を `migrate:fresh` で作り直すため、開発用 DB 名を指定しない)、`AttendanceDayDeletionCascadeTest`(FK 有効・無効の2件 PASS。休憩・休暇区間・日次計算・週次配賦・休暇の勤怠率ビューが残らない)、`assets/orphan-investigation.sql`(読み取り専用。分類: 1 削除経路由来=親の `attendance_day.deleted` があり子の `created_at` が最後の削除以前 / 2 作成前の残骸=親の created が子より後、または created・deleted が無い / 3 要確認)。docs/27・candidates を更新。
- 訂正: 仕様は「`AbstractLeaveAttendanceRateProjector` の削除は FK の cascade に頼る」としたが、`leave_attendance_rate_attendance_days` には外部キーが無く Projector が明示的に削除する(テストはその前提)。FK 無効でも子は残らず、現行コードの欠陥は確認されなかった。週次配賦はコマンドが超過なしの日を拒否するため、集約のイベントを persist して作った(ReadModel への直接書き込みはしない)。
- 未確認(このため「実装中」のまま): ① CI の `migrate-mysql57` の実行結果(ローカルに mysqld が無い。最初の CI 実行で失敗したテストを、MySQL 固有の不具合か SQLite 前提かに切り分け、後者はジョブの対象から外して理由をここに残す)、② 孤児27件の分類結果 → **2026-12-05 にユーザーが調査 SQL を実行し、3つの結果とも 0 件(行ごとの分類 0 件→区分ごとの件数 0 件→親イベントの有無 0,0)と報告**。調査時点では孤児行が無く、削除経路由来の欠陥は見つからなかったため、修正の変更セットは起票しない。実行したのは**本番環境**(2026-12-05)。本番に孤児行は無く(リハーサルのダンプの27件は本番には存在しない)、再生成の差分にも孤児は出ない想定。残りは ① の CI 実行結果のみ。
- CI 結果(2026-12-05。PR #135 の 8e514cb): `migrate-mysql57`・`tests`・`migrate-mysql`・`build` がすべて success。初回の実行で見つかった MySQL 5.7 での失敗15件の切り分けと修正・除外は `20261205-mysql57-ci-findings` に記録。
