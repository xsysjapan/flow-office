# special-leave-type-events(特別休暇の種別をイベント化し、種別ごとに集約・UUID にする)

ステータス: 完了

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

## 設計レビューの反映(2026-11-29、確定事項。論点1〜4の記述より優先する)

### 論点2の補足: 種別IDを持つ全クラスと型の規則
- イベント8クラス(`SpecialLeaveRequested`・`SpecialLeaveRequestApproved`・`Cancelled`・`Returned`・`Resubmitted`・`SpecialLeaveGrantRuleCreated`・`SpecialLeaveAccountGrantRegistered`・`SpecialLeaveAccountUsageDesignated`)は、プロパティを `public readonly string $specialLeaveTypeId;`(nullable は `?string`)と**非 promoted で宣言**し、コンストラクタ引数は `string|int $specialLeaveTypeId`(nullable は `string|int|null`)で受けて本体で `(string)` を代入する(Symfony serializer は `string|int` に JSON の整数をそのまま通す。引数名とプロパティ名は同じにする)。旧形式(整数 payload)を読めるテストを8クラスすべてで書き、`EventRestorabilityChecker` でも確かめる。
- Command 6つ(`GrantSpecialLeave`・`GrantSpecialLeaveToUsers`・`RequestSpecialLeave`・`CreateSpecialLeaveGrantRule`・`RegisterSpecialLeaveGrant`・`DesignateSpecialLeaveUsage`)・集約3(`SpecialLeaveRequestAggregate`・`SpecialLeaveGrantRuleAggregate`・`SpecialLeaveAccountAggregate:351,374` ほか)・Handler・Projector・Reactor の `int`/`?int` を `string`/`?string` に。`SpecialLeaveRequestOnWorkflowRequestReactor:50` の `(int) ($formData[...] ?? 0)` は `(string)` にし、空なら拒否(`?? 0` 廃止)。
- 読み取り側の整数前提を全件潰す: `grep -rnE "\(int\).*special_leave_type|\?int \$specialLeaveTypeId|int \$specialLeaveTypeId" backend/app` と、`MonthlyOvertimeCalculator:211,230`(groupBy)・`AttendanceExcelLeaveNote:40,96`(配列キー)・`AttendanceExcelBuilder:109-112`・`AttendanceController:758,771`・`LeaveUsageQuery:22,39,55`・`WorkflowRequestController:392`・`SpecialLeaveRequestApprover:42`・モデルの casts(`AttendanceDayLeave:50`・`AttendanceSpecialLeaveShortage:27` の `'integer'` を削除)。`(int)` に UUID を通すと 0 になり黙って誤動作するので、全件確認する。OpenAPI の `type: integer`(4箇所)とバリデーションの `integer`(4箇所)も直す。
- `WorkflowRequestDrafted::formData['special_leave_type_id']`(subjectType が special_leave_request の申請)が種別IDを持つ正データ。移行の書き換え対象に含める(`workflow_requests.form_data` は作り直しで再生成)。
- 表の型変更のマイグレーション: 子3表(grant_rules・requests・grants)の FK を外す → `special_leave_types.id` と子5表の列を uuid 型に変更(`attendance_day_leaves.special_leave_type_id` は `->nullable()` を必ず付ける。FK 無しの2表は FK 操作なし)→ FK を付け直す。`special_leave_grants_user_type_expires_index` が MySQL の長さの上限に当たらないことを確かめる。`SpecialLeaveType` モデルは `$incrementing=false`・`$keyType='string'`。SQLite でマイグレーションのテスト(nullable 保持・値が '1' のまま)。

### 論点3の補足: 3つの移行コマンドの関係・書き換え規則・共通化
- `ReadModelRebuilder::rebuild` の許可引数を、bool の列から「許可する検出器の集合」に一般化する。各移行(付与ルール・Drafted のバックオフィス設定・種別)は、自分のほかに他の保留中の移行の検出器も許可して作り直す(設計レビュー H2。互いに拒否して詰まるのを防ぐ)。
- 実行順は固定: **付与ルールの移行・Drafted の移行 → 種別の移行**。種別の移行は事前条件として「付与ルール・Drafted の移行が未了なら中止」を機械的に検査する(注意書きだけに頼らない)。付与ルール移行の Planner は、種別が旧形式の間は旧ID(文字列 '1')を、種別の移行後は uuid5 を出し、`GrantRuleSignatures` は種別IDを文字列で比較する(設計レビュー H3)。
- 書き換えの規則: `null` はそのまま/UUID 形式の値は触らない/キー(旧ID)に一致する整数・数字文字列は uuid5(`special-leave-type:{旧id}`)に書き換える/対応表に無い数字は**中止して件数と箇所を報告**(黙って残さない)。「何もしない」の判定は「検出器が0 かつ書き換え対象が0」(検出器だけだと、行はあるのにイベントに数字のIDが残る半端な状態を「対象なし」にしてしまう)。デプロイから移行までの間に入る新データ(旧種別への文字列 '1' のイベント、新しい Command で作った UUIDv4 の種別)も上の規則で正しく扱う。新 Command で作った種別(UUIDv4)は表に行もイベントもあるので検出器にかからない。
- 種別の created イベントの発生時刻は `min(種別行の created_at, その種別を参照する最古のイベントの時刻)`(参照より前に置く)。
- 番号の振り直し・メタ・補正ログ・バックアップ・スナップショット拒否(`assertNoSnapshots`)は、`GrantRuleBackfillMigrator`・`WorkflowDraftedBackOfficeSettingsMigrator` と**共通の基底クラス/trait に切り出し**、種別の移行は「挿入するイベントの列」と「payload の書き換え規則」だけを差し込む。
- 検証: 種別の移行用の署名(前例 `GrantRuleSignatures` と同じ形で旧ID→uuid5 の読み替えを反映)を作り、対象表は `special_leave_types` と種別IDを持つ表(ルール・申請・付与・休暇・不足)。それ以外が変われば全て戻す。種別の `created_at`/`updated_at` は更新履歴が無いため検証から除く。
- 検出器は `LegacySpecialLeaveTypeDetector`(`special_leave_types` に行があるのに `special_leave_type.created` が無い)に加え、種別IDが数字のまま残るイベントがある場合も保留として扱う(上の書き換え規則の「対象」を検出する。実装は設計レビューの H5 に従い、`detect()` と `rebuild` の拒否の両方に登録)。

### 論点4の補足: frontend
- `MySpecialLeavePage.tsx:86-87` の `Number(searchParams.get('typeId'))`・`Number.isInteger`(UUID では undefined になり申請し直しで種別が復元されない)、`attendanceWeeklyTotals.ts:62-91`・`AttendanceDayPage.tsx:1291` の `Map<number, …>`、`types.ts` の number と string の混在(:438・:623・:721・:1212〜:1272)、`api/specialLeave.ts` の4箇所、`hooks/useSpecialLeave.ts:66`、`AttendanceCalculationSummary.tsx:9`、`utils/resubmission.ts` を、`string` に統一する。実装の最後に `grep -rn "special_leave_type_id\|specialLeaveTypeId\|SpecialLeaveType\|typeId" frontend/src` で `Number(`・`parseInt` を全件確認する。

### 対象外の補足
- 種別の表を読む勤怠・Export の読み取りビュー化は別の変更セット(docs/03 3.10 の「既存の例外」に追記する)。種別が見つからないときの挙動(名前なし)は現行どおり。作り直しの最中(メンテナンス中)は種別の表が一時的に空になりうる。

### テストの追加
- 旧整数 payload を8クラスすべてでデシリアライズ(`string|int`)/ `WorkflowRequestDrafted.formData` の書き換えと「申請し直し」の経路 / 種別を参照する勤怠・月次集計・Export が UUID で通るシナリオ(黙った誤動作の検出)/ 3つの移行の組み合わせ(順序・拒否の解除・事前条件による中止)/ 検証不一致で全て戻る異常系 / `special_leave_types` を直接 insert している既存テスト約26ファイルを、共通ヘルパー(Command 経由で種別を作る。`tests/Support` に1つ)に直す。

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
- 2026-11-29 実装前の独立設計レビュー(general-purpose)を反映: 高 H1(ワークフロー formData の種別ID)・H2(3つの移行の rebuild 拒否が詰む)・H3(付与ルール移行との依存)・H4(`(int)` の全件)・H5(書き換え規則と冪等性)、中 M1〜M5、低 L1〜L3。
- 2026-11-29 初版(ユーザーの回答: 種別ごとに集約・UUID)。

## 実装結果
- backend: 種別の集約・Command(`CreateSpecialLeaveType`/`UpdateSpecialLeaveType`)・イベント(`special_leave_type.created`/`.updated`)・Projector。Controller は1 Command の dispatch のみ。種別IDを持つ表6つ(`special_leave_types` と子5表)を uuid 型に(マイグレーション `2026_11_29_000070`)。種別IDを持つ8イベントは旧整数 payload も読める(`string|int` を受けて `(string)` に正規化)。Command・集約・Handler・読み取り側の `(int)`・casts・OpenAPI・バリデーションを文字列に。`special_leave_types` を直接作っていた既存テスト約25ファイルを Command 経由のヘルパーに。
- 移行: 運用コマンド `events:backfill-special-leave-types`(試し実行が既定、`MAINTENANCE_COMMANDS`)、検出器 `LegacySpecialLeaveTypeDetector`、3つの移行の共通基底 `StoredEventBackfillMigrator`、`rebuild` の「保持」の仕組み(他の保留中の破壊的な移行の表を作り直し対象から外す。付与ルール↔種別のどちらの順でも詰まらず旧形式の行も消えない)。手順は docs/27 3.14。
- frontend: 種別IDを `string` に統一(16ファイル)。
- E2E を1本追加(`scenario-17-special-leave.spec.ts`、2 test)。追加の理由: 種別IDの型変更が frontend と backend の契約をまたぐのに、既存の E2E は特別休暇の画面を1つも通らず、画面から API までの結線を PHPUnit・単体では確かめられなかったため(原則16)。種別の作成・無効化・有効化、手動付与、申請、承認、残数の減少、`?typeId=` での種別の復元を通す。
- 検証: backend 全件 2640件成功、frontend 単体 1947件・tsc 成功、E2E(scenario-01・02・06・08・99)18件成功と scenario-17 の3回連続成功。
- 実装中に決めたこと(仕様に無かった判断): 種別IDのバリデーションは `required|string|exists`(整数で送る古いクライアントは 422)/ 保持する表を書く Projector は再生しない(保持する表と保持しない表の両方を書く Projector があれば作り直しを止める。現状は該当なし)/ Drafted の検出器は非破壊として、付与ルール・種別の移行は Drafted の保留が解けるまで動かない(順序: Drafted の移行を先に)。
- 未対応・注意: 種別の移行と付与ルールの移行の間(通常運用に戻る間)、特別休暇の付与ルールの表は旧い種別ID('1')のまま残る(続けて実行する運用を docs/27 に書く)。申請時点の設定(Drafted)の保留中に種別の移行が拒否されることの fixture テストと、formData の読み替えの移行 end-to-end は未テスト。MySQL での migrate の予行演習は未実施(CI の migrate-mysql ジョブで確認)。`support/ui.ts` の `pickDate` が今日のセルを選べない件は範囲外。
