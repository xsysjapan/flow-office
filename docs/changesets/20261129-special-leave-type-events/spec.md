# special-leave-type-events(特別休暇の種別をイベント化し、種別ごとに集約・UUID にする)

ステータス: レビュー中

## 変更要望と決定(ユーザーの回答 2026-11-29)
- 特別休暇の種別(`special_leave_types`)を、付与ルールと同じく Command → イベント → Projector にする(原則1・2)。
- 主キーは**種別ごとに集約・UUID**(docs/03 の規則。種別ID(連番)を参照する表・イベントの payload・Command・frontend をすべて UUID(文字列)に変える)。

## 背景・目的
種別は `SpecialLeaveController::storeType`/`updateType` が直接 DB を書いており、作り直しの対象にならず履歴も残らない。付与ルール・付与表のイベント化(`20261128-grant-rules-events`)の続きとして、特別休暇の直接書き込みを無くす。

## 現状(As-Is)(調査 2026-11-29、investigator)
- 書き手: `storeType`(INSERT: name・is_active・requires_grant)、`updateType`(UPDATE: 同3項目)のみ。削除・並び順の列は無い(一覧は name 順)。マイグレーション・シーダー・ファクトリによるデータ投入は無い。承認の設定は種別の列ではなく全体設定(`system_settings.special_leave_requires_approval`)。
- 主キー: 連番 bigint。`special_leave_type_id` を持つ表: `special_leave_grant_rules`(FK あり・cascadeOnDelete)・`special_leave_requests`(FK)・`special_leave_grants`(FK)・`attendance_special_leave_shortages`(unsignedBigInteger・FK 無し)・`attendance_day_leaves`(integer nullable・FK 無し)。ほかにも有る可能性があるので `grep -rn "special_leave_type_id" backend/database/migrations` で全件洗う。
- イベント payload の `int $specialLeaveTypeId`: `SpecialLeaveRequested`・`SpecialLeaveGrantRuleCreated`・`SpecialLeaveRequestApproved`/`Cancelled`/`Returned`/`Resubmitted`(?int)ほか。Commands: `GrantSpecialLeave`・`GrantSpecialLeaveToUsers`・`RequestSpecialLeave`・`CreateSpecialLeaveGrantRule`、`SpecialLeaveAccount` の `RegisterSpecialLeaveGrant`・`DesignateSpecialLeaveUsage` と各イベント。付与ルールの移行(`GrantRuleBackfillPlanner:183`・`GrantRuleSignatures:63`)も `(int)` で読む。
- 検証: `exists:special_leave_types,id` + `integer`(`SpecialLeaveController` 4箇所)。
- frontend: `types.ts` に number と string が混在(`SpecialLeaveType.id`・`special_leave_type_id` ほか)。`utils/resubmission.ts` は文字列化して使う。
- 前例: 付与ルールのイベント化(`20261128-grant-rules-events`)。ID 型変更のマイグレーション(`2026_11_29_000020`)・運用コマンド `events:backfill-grant-rules`(`GrantRuleBackfillMigrator`・`LegacyGrantRuleDetector`・`ReadModelRebuilder` の拒否)。

## 設計前提の検証
- 原則1・2: 種別を正データ(イベント)にし、`special_leave_types` は Projector が書く。
- 原則12・15: 種別を読む他の文脈(勤怠・エクスポート)は、種別の表を直接読んでいる(`AttendanceController`・`MonthlyOvertimeCalculator`・`AttendanceExcelBuilder`)。これは原則15の別の違反候補で、本変更では種別の表を読む先だけを UUID に対応させ、読み取りの整理(各文脈の読み取りビュー化)は対象外にする。
- 原則16: Command・Handler・移行をテストで網羅する。

## 仕様検討

### 論点1: 集約・Command・イベント
- 決定:
  - 1種別=1集約。ID は UUID(Handler が UUIDv4 を発番)。
  - Command: `CreateSpecialLeaveType`(name・is_active=true・requires_grant=true の既定は Handler で決める)・`UpdateSpecialLeaveType`(name・is_active・requires_grant。省略した項目は既存値を維持。集約の状態に現在値を持つ)。
  - イベント: `special_leave_type.created`・`special_leave_type.updated`(どちらも全項目 name・is_active・requires_grant を持つ。差分にしない)。更新の履歴は残る。Projector は `created_at` にイベントの発生時刻を入れる。
  - 検査: 名前の必須・100文字以内は現状の検証と同じ(Controller の validate はそのまま、集約で空文字を拒否)。種別の重複名は現状許しているので許す。
  - `SpecialLeaveController::storeType`/`updateType` は1つの Command の dispatch だけにする。ルートモデルバインディングは文字列 UUID で解決する。
- 未確定・要確認事項: なし

### 論点2: 種別IDを参照する側を UUID(文字列)にする
- 決定:
  - 表: 上の全ての `special_leave_type_id` 列と `special_leave_types.id` を文字列(uuid)型に変える(マイグレーションは型の変更のみ。値は '1','2' のまま。FK は付け直す。`attendance_day_leaves` は integer nullable → string nullable)。
  - イベント payload・Command・集約・Handler・Projector の `int $specialLeaveTypeId` を `string` にする。`exists:special_leave_types,id` の検証から `integer` を外す。
  - 旧イベントの扱い: 旧イベントの payload は整数。**データ移行(論点3)で `stored_events` の payload を作り直し**、移行の後は全て文字列(uuid5)になる。旧形式のままの間(移行前)でアプリが動くよう、イベントのコンストラクタ引数は `string|int` で受け(旧イベントを読めるよう)、`(string)` に正規化してプロパティに持つ。移行後は int が来ない。
- 未確定・要確認事項: なし(設計レビューで `string|int` の受け方と Spatie のシリアライザの挙動を確かめる)

### 論点3: 既存データの移行(管理画面の運用コマンド)
- 決定:
  - 運用コマンド `events:backfill-special-leave-types`(`AdminExecutable`、試し実行が既定、`MAINTENANCE_COMMANDS`。前例 `BackfillGrantRulesCommand`・`GrantRuleBackfillMigrator`)。1つのトランザクションで:
    1. 既存の `special_leave_types` の行から、uuid5(`special-leave-type:{旧id}`)を集約IDにした `special_leave_type.created` を作り、`stored_events` に data-correction の規則どおり行の `created_at` の位置へ挿入(番号の振り直し。前例の `remapPayload`・meta・補正ログの付け替えを使う)。更新の履歴は残っていないので、今の内容を作成時点の内容として記録する(過去の事実が決められない部分)。
    2. 既存の全イベントの payload の種別ID(旧整数)を、旧ID→uuid5 の対応で文字列に書き換える(付与ルールの作成イベントも含む。書き換えるイベントの種類と項目は設計レビューで洗い出す)。
    3. `ReadModelRebuilder::rebuild` で全表を作り直す(各表の種別ID列が uuid5 になる)。
    4. 移行前の行と比べて検証(旧ID→uuid5 の読み替え、変わった表の範囲)。合わなければ全て戻す。
    - 2回目は何もしない(冪等)。補正の記録・バックアップは `data-correction` の「部分的な書き換えの安全手順」に従う。
  - 検出器 `LegacySpecialLeaveTypeDetector`(`special_leave_types` に行があるのに `special_leave_type.created` が無い)を `CorrectionPendingService::detect()` と `ReadModelRebuilder::rebuild` の拒否に加える。
  - 付与ルールの移行(`GrantRuleBackfillPlanner`・`GrantRuleSignatures`)の `(int) special_leave_type_id` は文字列扱いに直す(まだ付与ルールの移行を実行していない環境でも両方が動くよう、実行順を docs/27 に書く: 付与ルールの移行 → 種別の移行)。
- 未確定・要確認事項: 実行順(付与ルールの移行を先にするか。本番は付与ルールの移行も未実行)。設計レビューで確定する。

### 論点4: frontend
- 決定: `SpecialLeaveType.id`・`special_leave_type_id`(付与ルール・申請・付与・勤怠の休暇)を `string` に統一する(`types.ts` の number/string 混在を直す)。API 関数・hooks・画面・stories・テストのモックを直す。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
(設計レビューの後に確定する)
- backend: 論点1〜3。docs/16・17・27・09(特別休暇)。
- frontend: 論点4。
- テスト(業務シナリオのテスト): 種別の作成・更新で Projector の結果と履歴、入口1回=1Command、旧イベント(整数 payload)の読み取り、移行コマンド(試し実行で何も変えない/本実行で全イベントの種別IDが uuid5/作り直しで同じ/2回目は何もしない/検出器が移行前に作り直しを拒否/検証不一致で全て戻る)、種別IDを参照する申請・付与・勤怠のシナリオが UUID で通る。

## 受け入れ条件
- 種別の作成・更新がイベントで記録され、表は Projector が書く(直接の書き込みが無い)。
- 種別IDを参照する全ての表・イベント・API・画面が UUID(文字列)で動く。
- 既存の行・イベントが管理画面の運用コマンドで移行でき、作り直しで同じ内容になる。移行前は作り直しが拒否される。
- 上のテストと全件の単体テスト、変えた画面を通る E2E の spec が通る。

## 対象外
- 種別の削除・並び順の追加(今も無い)
- 種別の表を読む他の文脈(勤怠・エクスポート)の読み取りビュー化(別の候補)
- 種別ごとの承認設定

## ドキュメントへの影響
- docs/09-usecases-paid-leave.md または特別休暇の節、docs/16-database-schema.md、docs/17-events.md、docs/27-release-runbook.md

## モック・アセット
なし

## 実装対象
- backend: `app/Domain/SpecialLeave`・`SpecialLeaveAccount`・`Attendance`・`EventSourcing`(移行)、Controller、migration、テスト
- frontend: 特別休暇の api・hooks・types・画面・テスト

## 検証方法
- backend: `DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress` 全件(JSON の failed 0)
- frontend: tsc・単体テスト全件
- E2E: 特別休暇・勤怠を通る spec(grep で特定)

## レビュー履歴
- 2026-11-29 初版(ユーザーの回答: 種別ごとに集約・UUID)。

## 実装結果
未着手
