# 申請種別マスタ(request_types)のイベント化と ID の UUID 化(B4)

ステータス: 実装中

## 変更要望(原文)
「B4はUUID化も含めてイベント化」(2026-12-05)。あわせてユーザーが提示した「CQRS・Event Sourcing 適用規約」(業務上の識別子を持つマスターは、マスターであることを理由にイベント管理から除外しない)に従う。

## 背景・目的
`request_types`(申請の識別・制御を担う業務マスター)が、管理画面から直接書かれている(`RequestTypeController::store/update`)。規約により、業務マスターの作成・変更・無効化はドメインイベントで表現する。特別休暇種別(`20261129-special-leave-type-events`)と同じ方法で、Command/Event/Projector 化し、ID を UUID にする。

## 現状(As-Is)
調査(2026-12-05)による事実:
- 列(現行): `id`(bigint)・`code`(unique)・`name`・`description`・`form_schema`(json)・`requires_attachment`・`attachment_max_size_kb`・`attachment_allowed_extensions`(json)・`eligible_role_codes`(json)・`requires_backoffice_task`・`backoffice_task_type`・`backoffice_department`・`export_amount_field`(廃止済み・未使用だが書ける)・`allowed_status_transitions`(json)・`is_active`・timestamps。FK は `workflow_requests.request_type_id`(bigint・nullable)のみ。
- 書き込み: `RequestTypeController::store`(:53)・`update`(:79)が `RequestType::create/update` を直接呼ぶ(トランザクション・イベントなし)。`RequestTypeSeeder`(7種を `firstOrCreate`)・過去の migration `2026_10_25_000002`(直接 update。履歴として残す)。削除 API は無い(無効化 `is_active` のみ)。権限 `permission:request_type.manage,any`(`routes/api.php:583-584`)。一覧 `GET /request-types`(:170)は申請画面でも使う。
- 読み取り: Workflow 文脈(`DraftWorkflowRequestHandler`・`SubmitWorkflowRequestHandler`・`BackOfficeTaskSettingsSnapshot`・`WorkflowRequestController`・`AttachmentController`・`BackOfficeTaskController`)。他文脈(Asset・Attendance・BackOffice)は `workflow_request.drafted` の payload か対応表を読み、`request_types` を直接読まない(原則15を守っている)。起票時に `backofficeTaskSettings`(`allowedStatusTransitions` を含む)をイベントへ写し取り、以後の判定はイベント側の値を使う。
- イベント: `WorkflowRequestDrafted.requestTypeId` は `?int`、`requestTypeCode`(`?string`)も持つ。subject 付きの申請は両方 null。過去イベントが `requestTypeCode` を必ず持つかは未確認(本番での確認 SQL が要る)。
- frontend: `RequestType.id: number`(`types.ts:225`)・`updateRequestType(id: number)`・`RequestTypeEditPage.tsx:45` の `Number(id)`・URL `/admin/request-types/:id`。申請画面は `code` で選択・送信し ID を使わない。`request_type_id`・`requestTypeId` は frontend/src に出現しない。
- テスト: `RequestType::query()->create/firstOrCreate` 等の直接作成が 21 ファイル 43 箇所(別の grep では app・database・tests 合計で約 24 ファイル 46 箇所。実装時に数え直して置き換え漏れを防ぐ)。`requestTypeId: null` を渡すテストは UUID 化の影響を受けない。Command 経由のヘルパーは無い(先例: `tests/Support/CreatesSpecialLeaveTypes.php`)。
- 先例のリリース移行(`SpecialLeaveTypeBackfillMigrator` 等)は `20261205-release-migration-removal` で削除される。

## 設計前提の検証
- 正データ/派生: 正はイベント(`request_type.created/updated`)。`request_types` は Workflow 文脈の Projector が書く派生データ(再生成可能)。起票時の設定のスナップショットを `workflow_request.drafted` が持つので、マスタを後から変えても過去の申請は変わらない(規約7)。
- 定義と実態: `docs/16:146-160` は `export_amount_field` を「廃止・未使用。互換のため残す」と書く。`docs/03:108-120` は「集約ルートを Projector 化する場合は主キーを UUID にする」とする(`request_types` も該当)。`docs/03` 3.2(`docs/03:26-31`)の例外一覧は `system_settings` と `device_heartbeats` だけで、`request_types` の直接書き込みは現行 docs でも例外ではない(違反)。
- イベントの意味: `request_type.created`(種別の新設)と `request_type.updated`(属性の変更。無効化・有効化を含む)の2つ。無効化を別イベントに分けるか(`is_active` の変更は業務上の意味が違う)は論点4。
- 原因の分類: 設計の誤り(業務マスターの直接書き込み)。
- 横展開: 同種の「マスタが直接書かれている」ものは、`system_settings` の業務設定・経費種別・備品種別・グループ種別などがあり得る。本変更は `request_types` のみ。残りは規約の棚卸し(`20261205-architecture-convention`)で候補にする。
- 廃止で読まれなくなるもの: `export_amount_field`(経費精算の専用ドメイン統合で読まれなくなった)。Controller の検証(`:92`)・`RequestTypeResource`(:28)・`RequestType` の fillable・`api/requestTypes.ts:20`・`types.ts:242`・frontend fixture 約20ファイル・docs/16 の「互換のため残す」を、本変更で取り除く。DB 列は migration で drop する。
- 補正・移行の実行経路: 既存行へのイベント作成・過去の `workflow_request.drafted` の `requestTypeId` の書き換えは、`data-correction` の流儀(過去のイベント履歴そのものを修正する。管理画面の運用コマンドから試し実行・実行。migration でデータを補正しない)。本番の実行はユーザーの明示許可の後(試し実行の結果を示す)。
- 一覧のページング: 申請種別は件数が少ないため変更なし。項目名の論理名: 管理画面の項目は既存の論理名のまま。コード(`code`)の編集不可の表示だけを足す(論点1)。

## 仕様検討

### 論点1: ID の決め方
- 選択肢: A. 旧ID基準 `uuid5('request-type:'.旧ID)`(先例と同じ。環境ごとに異なる)。B. `code` 基準 `uuid5('request-type:'.code)`(決定的。`code` を不変にする必要がある)。
- 決定: B。新規作成でも ID は `uuid5` で `code` から決める。名前空間は `Uuid::NAMESPACE_URL`(既存の `ConfigureAssetNumberRuleHandler.php:46` と同じ)、名前は `'request-type:'.$code` に固定し、将来変更しない(`Domain/Workflow/Support/RequestTypeIds` に定数と生成関数を置く)。`code` は作成後に変更できない(更新の Command・API・画面で `code` を受け付けない。編集画面では読み取り専用で表示)。同じ `code` の再作成は、集約IDが同じになるため、`CreateRequestTypeHandler` が `DomainRuleException`(「同じコードの申請種別が既にあります。」)で拒否する(現行の `unique` 検証の置き換え。API は 422)。
- 理由: `code` は unique で、seed・E2E・開発・本番で同じ ID になる。`code` は既に申請画面・Reactor が識別に使っており、実質的な業務キーである。
- 未確定・要確認事項: 現行 `update` API が `code` の変更を受けるため、本番で `code` を変更した履歴がないかは、移行コマンドの試し実行で検出する(`request_types` の `code` の重複・欠落、過去イベントの `requestTypeCode` と現在の `code` の食い違いを報告して止める)。

### 論点2: 過去の `workflow_request.drafted` の `requestTypeId`
- 選択肢: A. `stored_events` の payload を書き換え(整数→UUID。`data-correction` の第一選択)。B. イベントは整数のまま、Projector が `requestTypeCode` から UUID を決める。
- 決定: A。`requestTypeId` が整数のイベントを、その種別の UUID に書き換える。対応は、migration 後も `request_types.id` に旧整数(文字列 '1','2'...)が残っている状態(論点3-1)で、運用コマンドが `request_types` の `id → code` を引き、`RequestTypeIds::uuid($code)` に変換する。`requestTypeCode` は残す。書き換えは `StoredEventCorrector` の REWRITE(payload のみ)で行う。
- 理由: B は `requestTypeId` の意味が二重になる(整数と UUID)。A は先例(特別休暇種別)と同じで、作り直しの結果が一意になる。
- 未確定・要確認事項: 過去イベントの `requestTypeId` が `request_types` に無い整数(削除された種別)の場合は、試し実行で検出して止める(推測で補わない)。

### 論点3: 移行の実行方法
- 決定: スキーマの migration と、データの運用コマンドを分ける。
  1. migration(スキーマのみ。`2026_11_29_000070` の先例どおり、値は変えない): `request_types.id` と `workflow_requests.request_type_id` を UUID 型(char(36))に変える(FK を外して型変更し付け直す。既存の値 '1','2'... はそのまま)。`export_amount_field` 列を drop。データを migration で置換しない(`data-correction` §3)。
  2. 運用コマンド `events:migrate-request-types`(`#[AdminExecutable]`、`MAINTENANCE_COMMANDS` に登録。試し実行・実行): 既存の `request_types` の全行に `request_type.created` を、`RequestTypeAggregate` 経由で**末尾に追記**する(集約ID=`RequestTypeIds::uuid($code)`。`StoredEventCorrector` は REWRITE と DELETE だけで過去への挿入はできないが、`WorkflowRequestProjector` は `request_types` を読まず、再生は id 順でも `request_type.created` の位置に依存しないため、末尾追記で足りる)。過去の `workflow_request.drafted` の `requestTypeId` の書き換えは `StoredEventCorrector` の REWRITE。1トランザクション。最後に作り直し(`ReadModelRebuilder::rebuild($dryRun)`。`$handled` 引数は D5 で消える)。検証: 移行前後の `request_types` の内容(`id` 以外)と `workflow_requests` の `request_type_id` の対応(旧整数→UUID)が一致。
  3. 保護: `docs/changesets/release-order-20261205.md` の「再生成の保護」のとおり、作成イベントの無い `request_types` の行がある間は `read-models:rebuild` を拒否する検査を、`ReadModelRebuilder` の入口に新規に足す(旧 `RebuildBlockers` の流用ではない)。移行コマンドの本番実行の記録の後に削除する(削除のタイミングを実装結果に記録)。
- 理由: データ補正を migration で行わない(`data-correction`)。運用コマンドで管理画面から試し実行・実行できる。`20261205-release-migration-removal` の後に実施するが、Correction の基盤は残る(RewriteとDELETEで足りる範囲に限る)。
- 未確定・要確認事項: 本番の実行は、試し実行の結果をユーザーに示して明示的な許可を得てから行う。実行日時は docs/27 に記録する。実施の前に、本番で「`requestTypeId` が非 null で `requestTypeCode` が null のイベント」の件数を確認する(確認 SQL: `SELECT COUNT(*) FROM stored_events WHERE event_class='workflow_request.drafted' AND JSON_EXTRACT(event_properties,'$.requestTypeId') IS NOT NULL AND JSON_EXTRACT(event_properties,'$.requestTypeCode') IS NULL;`。0 でなくても、論点2の `id → code` の対応で書き換えられるので止まらない。記録のために確認する)。

### 論点4: イベントの粒度と更新方式
- 決定: `request_type.created`(全項目)と `request_type.updated`(全項目。PUT が全項目を送るため差分にしない)の2つ。無効化・有効化は `updated`(`is_active` の変更)で表す。項目: `code`・`name`・`description`・`form_schema`・`requires_attachment`・`attachment_max_size_kb`・`attachment_allowed_extensions`・`eligible_role_codes`・`requires_backoffice_task`・`backoffice_task_type`・`backoffice_department`・`allowed_status_transitions`・`is_active`。`export_amount_field` は持たない。
- 理由: 先例(`SpecialLeaveTypeCreated/Updated`)と同じ。無効化を別イベントにする意味の差(業務上の事実の違い)は小さく、`is_active` の変更は `updated` の差分として読める。
- 未確定・要確認事項: 無効化を `request_type.deactivated` として分けるか。分けないことを仮決定とし、レビューで指摘があれば直す。

### 論点5: 削除・`form_schema` の検証
- 決定: 削除の API は設けない(無効化のみ。現状維持)。`form_schema` のサーバー側の検証は対象外(現状 frontend のみ。別の課題)。
- 理由: 業務上の同一性を維持するため。

### 論点6: API・frontend の互換
- 決定: `request_type.id` は UUID 文字列になる。frontend の `RequestType.id: string`、`updateRequestType(id: string)`、`RequestTypeEditPage` の比較を文字列比較にする。backend と frontend は同じリリースで配置する(docs/27)。申請画面は `code` を使うので変更なし。
- 理由: ID を使う箇所が管理画面だけに限られる。

### 論点7: テスト基盤
- 決定: `backend/tests/Support/CreatesRequestTypes.php`(trait。`createRequestType(array $attributes)` が `CommandBus` で `CreateRequestType` を dispatch。ID は `code` から決まるため、テストの `code` が同じなら同じ ID になる)を新設し、直接作成 43 箇所(21 ファイル)を置き換える。`RequestTypeSeeder` は Command 経由にする(ID が決定的なので再実行しても冪等)。`firstOrCreate` の置き換えは「存在すれば何もしない」ヘルパー(`createRequestTypeIfMissing`)で表す。
- 理由: 原則2(ReadModel を直接書かない)と、先例(`CreatesSpecialLeaveTypes`)に揃える。

## 仕様確定事項(まとめ)
1. 【backend】`Domain/Workflow/`(`RequestTypeAggregate`・`CreateRequestType`/`UpdateRequestType` Command と Handler・`RequestTypeCreated`/`RequestTypeUpdated` Event・`RequestTypeProjector`。`event_class_map` に `request_type.created`・`request_type.updated`)。Handler が `uuid5('request-type:'.code)` を決める。`UpdateRequestTypeHandler` は `code` の変更を拒否する。`RequestTypeController::store/update` は各1 Command の dispatch だけにする(原則17)。`RequestType` モデルは `$incrementing=false`・`$keyType='string'`。`WorkflowRequestDrafted.requestTypeId`・`WorkflowRequestAggregate`・`DraftWorkflowRequestHandler`(`$requestType?->id`)・`WorkflowRequestProjector` を `?string` に。`RequestTypeResource` から `export_amount_field` を外す。OpenAPI(`{requestType}` を uuid、`export_amount_field` を外す)を更新。
2. 【migration】論点3の1(型変更のみ。値は変えない)。down() は UUID 行があると失敗してよい(先例と同じ)が、`migrate:rollback` が CI の `migrate-mysql`(8.0)・`migrate-mysql57` で通る形にする(データが無い状態での往復)。
3. 【運用コマンド】論点3の2・3。実装・テスト(旧形式のデータ(整数の `requestTypeId`・作成イベントの無い行)から、移行後に作り直しても同じ結果になること、未知の ID・重複 code で止まること、試し実行で何も書き換わらないこと)。
4. 【テスト】`CreatesRequestTypes`(論点7)。Command/Handler/Projector/Controller のテスト(作成・更新・無効化・`code` 変更の拒否・権限・`workflow_request.drafted` の `requestTypeId` が UUID・作り直しで `request_types` が再現される・起票後にマスタを変えても過去の申請が変わらない)。直接作成 43 箇所の置き換え、`WorkflowRequestFlowTest.php:439-469`(API)・`SwaggerDocumentationTest.php:56-59` の更新。`ReleaseWorkflowDraftedRulesTest` 等の移行専用テストは `20261205-release-migration-removal` で削除される。
5. 【frontend】型・API・hooks・`RequestTypeEditPage`(`code` を読み取り専用)・`RequestTypeListPage`・fixture 約20ファイル(`id` を文字列に、`export_amount_field` を削除)。`scenario-00-master-data` の申請種別の画面を通ることを確かめる(その spec だけ流す)。
6. 【docs・skill】`docs/16`(`request_types` 節・UUID・`export_amount_field` の削除・マスタ一覧)、`docs/17-events.md`(新イベント)、`docs/10`(起票時点の値)、`docs/27`(新しい手順と実行記録の枠。本番 SQL の `t.id = w.request_type_id` は履歴として注記)、`docs/03`(3.2 の例外一覧・3.10 の記録: `request_types` の直接書き込みの是正)、`.claude/skills/add-workflow-request-type/SKILL.md`(「`request_types` に直接追加」を Command 経由に)、`.claude/skills/add-domain-event` の参照、`docs/changesets/candidates-20261204.md`(B4 完了)。

## 受け入れ条件
- 申請種別の作成・更新・無効化が `request_type.created/updated` として `stored_events` に記録され、`request_types` は Projector だけが書く(アーキテクチャテストで Controller・Seeder・テストの直接書き込みが無い)。
- `read-models:rebuild` で `request_types` が再現され、再実行しても `changed_tables` が0。起票後にマスタを変えても過去の申請の設定(`backofficeTaskSettings`)は変わらない。
- `request_types.id`・`workflow_requests.request_type_id`・`WorkflowRequestDrafted.requestTypeId` が UUID 文字列で、API の `request_type.id` が UUID 文字列。`code` は更新で変更できない。
- 運用コマンド `events:migrate-request-types` が、旧形式のデータから作成イベントの追加と `requestTypeId` の書き換えを行い、移行後に作り直しても同じ結果になる(テスト)。試し実行は何も書き換えない。
- `export_amount_field` が API・Resource・モデル・DB 列・frontend・docs に残っていない(`grep` で0件。過去の migration を除く。`ExportController.php:617` のコメントは直す)。
- backend の全テスト(CIと同じ条件)、frontend の全 Vitest・型チェック・lint が PASS し、`scenario-00-master-data` が PASS する。
- 本番の移行は、試し実行の結果を示してユーザーの許可を得てから実行する(実行記録は docs/27)。

## 対象外
- `form_schema` のサーバー側の検証。削除 API。申請種別ごとの承認者設定(E1)。
- 他の業務マスターのイベント化(`system_settings` の業務設定・経費種別など。`20261205-architecture-convention` の棚卸しで候補にする)。
- 過去の migration `2026_10_25_000002`(履歴として残す)。

## ドキュメントへの影響
仕様確定事項6のとおり。`docs/changesets/20261129-special-leave-type-events/spec.md` は変更しない(履歴)。

## モック・アセット
なし

## 実装対象
backend(Workflow 文脈の Aggregate・Command・Handler・Event・Projector・Controller・Seeder・migration・運用コマンド・保護の検査・テスト 21+ ファイル)、frontend(型・api・hooks・画面・fixture 約20)、docs・skill。

## 検証方法
`cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`(全件。CIと同じ条件も)、`cd frontend && npx vitest run --project unit`・型チェック・lint、`scenario-00-master-data` の E2E のみ。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: 重大(承認者 null の許容が連鎖全体に及ぶ→B1 を別の変更セットに分離、`StoredEventCorrector` は過去への挿入ができない→末尾追記に変更、migration での ID 置換は旧整数と code の対応が消える→型変更のみにして運用コマンドで書き換え、`drafted_at` は同一秒で順序が決まらない→`stored_event_id`、再生成の順序の矛盾→`release-order-20261205.md` で固定)と要修正(確認事項の丸投げの解消・E5 の所有者チェックの先例の誤り・E4 の builder の署名・CI の検証手順・規約の原則1の改訂など)を反映した。

## 実装結果
実装・テストは完了。本番の移行(`events:migrate-request-types` の試し実行・実行)はユーザーの明示許可の後に行うため、変更セットは「実装中」のまま(実行記録は docs/27 3.17 に記入して完了にする)。
- backend: `RequestTypeAggregate`・`CreateRequestType`/`UpdateRequestType`(+Handler)・`RequestTypeCreated`/`RequestTypeUpdated`(`request_type.created`/`updated`。`export_amount_field` は持たない)・`RequestTypeProjector`・`RequestTypeIds`(uuid5(NAMESPACE_URL, 'request-type:'.code))。`RequestTypeController::store/update` は各1 Command。同じ code の再作成と code の変更は 422。`WorkflowRequestDrafted.requestTypeId` は `?string`。`RequestTypeSeeder` は Command 経由で冪等。migration `2026_12_05_000020`(型変更のみ・`export_amount_field` を drop)。`ReadModelRebuilder` の入口に、作成イベントの無い `request_types` の行があれば拒否する保護検査(移行コマンドの本番実行の記録後に削除する)。
- 運用コマンド `events:migrate-request-types`(`#[AdminExecutable]`・`MAINTENANCE_COMMANDS` 登録)。実装は2段: (a) `StoredEventCorrector`(REWRITE)で過去の `workflow_request.drafted` の `requestTypeId` を UUID へ書き換え(バックアップ表の DDL を含むため MySQL では暗黙コミットがあり1トランザクションに包めない。補正ログと「作成済みは追記しない」で冪等・再実行可能)、(b) 作成イベントの末尾追記・作り直し・検証を1トランザクション(検証が合わなければ (b) を戻す)。未知の整数 ID・code の食い違い・重複 code・空の code は試し実行・本実行とも終了コード1で何も書かずに止まる。試し実行は計画(件数・旧ID→code→新ID・問題)の読み取りのみで、何も書き換えない。
- 判断の記録: `request_types.created_at/updated_at` は移行時刻になる(過去への挿入ができないため。docs/27 3.17 に注記)。`UpdateRequestType` は送られた項目だけを持つ形(PUT の省略と null 化を区別するため)。作成イベント追記の間だけ `RequestTypeProjector` を外し、追記後の作り直しで再生する。MySQL での migration の往復は SQLite でのみ確認し、CI の `migrate-mysql`・`migrate-mysql57` で確認する。
- frontend: `RequestType.id: string`、`export_amount_field` の削除、`CreateRequestTypeInput`/`UpdateRequestTypeInput` の分割(更新に code を送らない)、編集画面で code は読み取り専用、fixture のUUID化。
- テスト: backend `RequestTypeAggregateTest`(10)・`RequestTypeEventsTest`(14)・`RequestTypeRebuildTest`(4)・`MigrateRequestTypesCommandTest`(8+)・`RequestTypesWrittenOnlyByProjectorTest`(2)、直接作成 43 箇所(19 ファイル)を `CreatesRequestTypes` へ置き換え。
- 検証(メインで再実行): backend 全件をCI相当で 2636件 PASS、frontend vitest 2028件・tsc PASS、E2E(scenario-00・05・09・99)PASS。
- 残り: 本番での移行コマンドの試し実行→ユーザーの許可→実行→保護検査の削除(別の小さな変更)。本番の確認 SQL(`requestTypeId` 非 null かつ `requestTypeCode` null の件数)も記録する。
