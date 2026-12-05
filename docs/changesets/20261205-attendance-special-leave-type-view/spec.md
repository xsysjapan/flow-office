# 勤怠・Export が読む特別休暇種別を、勤怠文脈の読み取りビューにする(B3)

ステータス: 完了

## 変更要望(原文)
「代休・産休以外の残タスクを全て対応してください。」(2026-12-05)。対象: `candidates-20261204.md` の B3(勤怠・Export が `special_leave_types` を直接読む)。

## 背景・目的
他の文脈のテーブル(`special_leave_types`、特別休暇文脈の ReadModel)を、勤怠・Export が直接読んでいる(原則15の違反。`docs/03-architecture.md` 3.10 に未了として記録)。勤怠文脈が特別休暇種別のイベントを購読して、自文脈の読み取りビューを持つ形にする。

## 現状(As-Is)
調査(2026-12-05)による事実:
- 直接読む3か所: `AttendanceController.php:771-788`(`specialLeaveBalanceWarnings`。`SpecialLeaveType::query()->whereIn('id', …)` の行全体。使う項目は `name`(:781,788 のメッセージ)と `requires_grant`(:777 の絞り込み)。対象日付は `AttendanceSpecialLeaveShortage`〔:764〕から)、`Domain/Attendance/Services/MonthlyOvertimeCalculator.php:225-227`(`pluck('name','id')`。入力は `attendance_day_leaves` の `activeForRange`)、`Domain/Export/Services/AttendanceExcelBuilder.php:110-112`(`pluck('name','id')`)。いずれも `is_active` では絞っていない(履歴の表示のため、無効な種別の名前も引ける必要がある)。
- 種別のイベントは既にある: `special_leave_type.created`/`updated`(全項目: name・isActive・requiresGrant。`SpecialLeaveTypeAggregate.php:28-48`)、Projector `SpecialLeave/Projectors/SpecialLeaveTypeProjector.php:17-51`(Created は upsert、Updated は行が無ければ何もしない)。変更セット `20261129-special-leave-type-events` で実装済み。
- 勤怠文脈の先例: `AttendanceDayLeaveProjector.php`(休暇のイベントを購読し `attendance_day_leaves` を作る。他文脈のイベントの購読による自文脈の読み取りビュー=原則15の形)。勤怠の休暇ビューが持つ種別の項目は `special_leave_type_id` だけで、名前・`requires_grant` は持たない。
- Projector は `Domain/*/Projectors/*.php` から自動検出され、`ReadModelTableLister` が書き込み先の表を作り直しの対象に自動で入れる。
- 原則2・15の例外記録: `docs/03-architecture.md:294-296`。

## 設計前提の検証
- 正データ/派生: 正は特別休暇種別のイベント。勤怠の読み取りビューは派生データ(再生成可能)。
- 定義と実態: `special_leave_types` は特別休暇文脈の ReadModel。勤怠が読むと、特別休暇側のテーブル構造に勤怠が依存する。
- イベントの意味: 変更なし(既存のイベントを購読するだけ)。
- 原因の分類: 設計の誤り(他文脈の ReadModel の直読み)。
- 横展開: 同種の直読みが他にもあるか(`special_leave_types` 以外)は、`WorkflowTablesNotReadByOtherContextsTest` と同様の検査の拡張が別途要る(対象外)。
- 業務の判定の置き場所: `AttendanceController.php:777` の `requires_grant` による警告の絞り込みは、Controller にある業務の判定(原則9)。
- 補正・移行: 新しい表は、イベントから `read-models:rebuild`(運用コマンド)で埋める。migration でデータを補正しない。一覧のページング・項目名の論理名: 該当なし。

## 仕様検討

### 論点1: 勤怠の読み取りビューの内容
- 選択肢: A. `id`・`name`・`requires_grant` のみ。B. `is_active` も持つ。
- 決定: B(`id`・`name`・`requires_grant`・`is_active`)。
- 理由: 今の3か所で使うのは `id`・`name`・`requires_grant` だけだが、無効化した種別の扱い(例: 警告から除外するか)が将来必要になる可能性があり、イベントが全項目を持つので持たせて不利益が無い。無効な種別も引けるようにする(`is_active` で絞らない)。
- 未確定・要確認事項: なし

### 論点2: `requires_grant` による警告の絞り込み
- 選択肢: A. 読み取りビューに寄せる(ビューへの問い合わせで絞る)。B. 勤怠の判定として別の Service(`SpecialLeaveBalanceWarningPolicy` 等)に移す。
- 決定: B。`Domain/Attendance/Services/SpecialLeaveBalanceWarningPolicy`(名前の衝突は `Glob` で確認)に、警告の対象にする種別の判定と文言の組み立てを移し、Controller は呼び出すだけにする。
- 理由: 業務の判定を Controller に置かない(原則9)。ビューは事実(種別の名称・属性)を持ち、判定は Service が行う。テストで直接呼べる単位になる(原則16)。

### 論点3: 新しい表のリリース・作り直し
- 決定: 新しい表(`attendance_special_leave_types`)を migration で作り、デプロイ後に `read-models:rebuild`(運用コマンド)で埋める。`20261205-release-migration-removal` の後は `ReleaseReadModelChanges` が無いので、docs/27 に「デプロイ後に `read-models:rebuild` を実行する」を書く。作り直しの前は3か所の読み取りが空になるため、Service は種別が見つからなくても落ちず、名前の代わりに ID を出さない(警告・Export の種別名は空欄。再生成までの短い間のみ)。
- 理由: 派生データの追加は再生成で埋める(原則2)。

## 仕様確定事項(まとめ)
1. migration: `attendance_special_leave_types`(`id` string 主キー〔種別のUUID〕・`name`・`requires_grant`・`is_active`・timestamps)。モデル `AttendanceSpecialLeaveType`(`$incrementing=false`・`$keyType='string'`)。
2. Projector `Domain/Attendance/Projectors/AttendanceSpecialLeaveTypeProjector`: `special_leave_type.created`(upsert。作成日時はイベントの発生時刻)・`updated`(行が無ければ何もしない)を購読。他の表は読まない。
3. 3か所の置き換え: `AttendanceController::specialLeaveBalanceWarnings`(Service 経由)・`MonthlyOvertimeCalculator.php:225-227`・`AttendanceExcelBuilder.php:110-112` が `AttendanceSpecialLeaveType` を読む。`SpecialLeaveType` モデルへの参照を勤怠・Export から無くす。
4. `SpecialLeaveBalanceWarningPolicy`(論点2)とそのテスト(`requires_grant` が true の種別だけ警告・name をメッセージに出す・無効な種別も名前を引ける・種別が見つからない場合)。
5. テスト: Projector(created/updated/順序非依存)・作り直し(`attendance_special_leave_types` が再現される。`ReadModelTableLister` の漏れの検査が通る)・3か所の読み取り・アーキテクチャテスト(勤怠・Export が `special_leave_types`・`SpecialLeaveType` を読まない)。特別休暇種別を作るテストは既存の `tests/Support/CreatesSpecialLeaveTypes.php`(Command 経由)を使う。
6. docs: `docs/03-architecture.md` 3.10 から B3 を削除し是正済みと記録、`docs/16-database-schema.md`(新しい表)、`docs/27-release-runbook.md`(デプロイ後の `read-models:rebuild`)、`docs/changesets/candidates-20261204.md`(B3 完了)。

## 受け入れ条件
- 勤怠・Export が `special_leave_types`/`SpecialLeaveType` を読まず、勤怠の読み取りビューだけを読む(アーキテクチャテストと `grep` で確認)。
- 特別休暇の残高警告・月次の時間外計算・Export の種別名が、変更前と同じ結果になる(既存の勤怠・Export のテストが PASS)。
- `read-models:rebuild` で `attendance_special_leave_types` が再現され、再実行しても `changed_tables` が0。
- backend の全テスト(CIと同じ条件)が PASS する。

## 対象外
- 他の直読み(`special_leave_types` 以外)の洗い出しと是正。`SpecialLeaveTypeSignatures` 等の移行検証(`20261205-release-migration-removal` で削除)。

## ドキュメントへの影響
仕様確定事項6のとおり。

## モック・アセット
なし

## 実装対象
backend(migration・モデル・Projector・Service・Controller・MonthlyOvertimeCalculator・AttendanceExcelBuilder・テスト)、docs。

## 検証方法
`cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`(全件。CIと同じ条件も)。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: 重大(承認者 null の許容が連鎖全体に及ぶ→B1 を別の変更セットに分離、`StoredEventCorrector` は過去への挿入ができない→末尾追記に変更、migration での ID 置換は旧整数と code の対応が消える→型変更のみにして運用コマンドで書き換え、`drafted_at` は同一秒で順序が決まらない→`stored_event_id`、再生成の順序の矛盾→`release-order-20261205.md` で固定)と要修正(確認事項の丸投げの解消・E5 の所有者チェックの先例の誤り・E4 の builder の署名・CI の検証手順・規約の原則1の改訂など)を反映した。

## 実装結果
- migration `2026_12_05_000030`(`attendance_special_leave_types`。id は string(36) 主キー)、モデル `AttendanceSpecialLeaveType`、`AttendanceSpecialLeaveTypeProjector`(`special_leave_type.created` は upsert・`updated` は行が無ければ何もしない。順序非依存)、`SpecialLeaveBalanceWarningPolicy`(`requires_grant` が true の種別だけ警告・文言の組み立て。Controller は呼ぶだけ)。`AttendanceController`・`MonthlyOvertimeCalculator`・`AttendanceExcelBuilder` は勤怠のビューを読み、`SpecialLeaveType`・`special_leave_types` への参照は勤怠・Export に無い(アーキテクチャテスト `AttendanceDoesNotReadSpecialLeaveTypesTest` で確認)。
- 種別が見つからない行は、現行どおり警告しない(付与の要否が判定できないため)。Export の種別名は空欄。再生成までの短い間のみ。
- テスト: Projector 5・Policy 5・作り直し 3(再実行で changed_tables=0)・アーキテクチャ 1。
- 検証(メインで再実行): backend 全件をCI相当で 2636件 PASS、frontend vitest・tsc PASS。
- デプロイ手順: docs/27 3.16(デプロイ後に `read-models:rebuild`。リリース B の1回の再生成で埋まる)。
