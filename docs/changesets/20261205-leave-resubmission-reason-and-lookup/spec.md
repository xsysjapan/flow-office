# 取消の再申請で取消の理由を引き継ぐ・休暇申請の個別取得API・E2E の日付(E4・E5・C5の残り)

ステータス: 完了

## 変更要望(原文)
「代休・産休以外の残タスクを全て対応してください。」(2026-12-05)。対象: `candidates-20261204.md` の E4(取消の再申請で前回の取消の理由を引き継ぐ)・E5(休暇申請の個別取得 API)・C5 の残り(`toISOString().slice(0,10)` の E2E)。

## 背景・目的
- E4: 差戻された取消の申請から「申請し直す」と、取消ダイアログの理由欄に、前回の取消の理由ではなく元の休暇の理由が入る。
- E5: `useLeaveRequestLookup` が、自分の申請一覧を先頭の頁から順に走査して1件を探している(個別取得 API が無い)。
- C5: JST の環境で E2E の日付が1日ずれる箇所が残っている。

## 現状(As-Is)
調査(2026-12-05)による事実:
- E4: 取消の理由は `workflow_requests.form_data.reason` にだけ保存される(有給 `PaidLeaveController.php:791-821`〔reason は :810〕、特別休暇 `SpecialLeaveController.php:654-683`〔:673〕、代休 `CompensatoryLeaveController.php:454-484`〔:473〕)。取消用 subject の `reason` は元の休暇の理由(`WorkflowRequestController.php:311-337` `buildPaidLeaveRequestSubject` の :332 は `$request->reason`、特別休暇・代休の builder :356-370・:437-449 も同じ)。`WorkflowRequestResource.php:21` は `form_data` を返すが、`utils/resubmission.ts:50-64` の取消分岐は `subject.reason`(元の休暇の理由)を `reason` クエリに入れる。受け側は `LeaveCancelFromResubmission.tsx:28-77` → `LeaveCancelDialog.tsx:58`。承認者向けの `WorkflowRequestSubjectDetail` が取消の subject の `reason` を何と表示しているかは未確認。
- E5: 休暇3種の個別 GET は無い(`routes/api.php`: 有給 `:431-432`〔mine・to-approve〕、特別休暇 `:471-472`、代休 `:498-499`)。`/shift-swap/requests/{shiftSwapRequest}`(GET :524)と `/workflow-requests/{id}`(GET :175)には個別 GET がある。応答の Resource(`PaidLeaveRequestResource`・`SpecialLeaveRequestResource`・代休)は取消 API の応答で既に使われている。`useLeaveRequestLookup.ts:19-27`(`findMyLeaveRequest` が `meta.last_page` まで走査)。権限: 有給の `mine` のみ `ability:leave:self:read`(:431)で、特別休暇・代休の `mine` にはルート単体のミドルウェアが無い(グループ側は未確認)。
- C5: `toISOString().slice(0,10)` が `scenario-04`(:31,:173,:313-315)・`scenario-06`(:39)・`scenario-07`(:305。`Date.UTC` で統一済み)・`scenario-08`(:409,:410,:440,:441,:472〔Date.UTC〕)・`scenario-09`(:410)・`scenario-13`(:91)・`scenario-99`(:342,:346,:534)に残る。`scenario-10` は :307 が `getTimezoneOffset` で補正した後の `toISOString().slice(0,10)`、:351 が同様の補正後の `slice(0,16)`(日時)。既存の `e2e/support/date.ts` の `toLocalIsoDate`(ローカル日付)は `scenario-03`・`scenario-17`・`support/api.ts` で使用済み。Playwright の設定に `timezoneId`・`TZ` の指定は無い。JST で必ずずれるのは「ローカル真夜中を作って UTC 文字列にする」箇所(`scenario-04:313-315`・`scenario-99:534`・`scenario-06:39`)、JST の 00:00〜09:00 だけずれるのは「今」をローカルで加減算して UTC 文字列にする箇所(`scenario-08:409,410,440,441` ほか)。UTC で統一済みの `scenario-07`・`scenario-08:472` を `toLocalIsoDate` に単純に差し替えると壊れる。

## 設計前提の検証
- 正データ/派生: E4 は取消の理由=ワークフローの `form_data.reason`(正)。subject の `reason` は元の休暇の理由(別の意味)。1つの項目名が2つの意味(元の休暇の理由/取消の理由)で使われていないかを論点1で確かめる。
- 定義と実態: 取消の subject の `reason` は元の休暇の理由で、取消の理由ではない。命名が実態とずれているため、新しい項目を足して区別する。
- イベントの意味: 変更なし。
- 原因の分類: E4 は実装の抜け(取消の理由を subject に持たせていない)。E5 は設計の欠落(個別取得 API が無い)。C5 は実装のミス(タイムゾーン)。
- 横展開: E4・E5 とも有給・特別休暇・代休の3種に同じ変更(`ui-interaction-patterns` §2.25)。
- 廃止で読まれなくなるもの: `useLeaveRequestLookup` の一覧走査(個別 GET に置き換えて削除)。
- 補正・移行: なし。一覧のページング: E5 は一覧ではなく個別取得。項目名の論理名: 承認者向け画面の取消の理由の表示ラベルを論点1で確認する。

## 仕様検討

### 論点1: E4 — 取消の理由をどこで持つか
- 選択肢: A. frontend だけで `request.form_data.reason` を使う。B. 取消用 subject に `cancellation_reason` を足し、subject の `reason`(元の休暇の理由)は変えない。
- 決定: B。
- 理由: 取消の理由と元の休暇の理由は別の意味で、承認者向けの詳細でも区別して見せるべき。A は `form_data` の中身(型 `Record<string, unknown>`)に画面が依存する。差戻し後に `form_data` が変わらないことの確認(A の前提)も要らない。
- 内容: 取消用 subject の builder(3種。`WorkflowRequestController.php` の取消分岐)が `cancellation_reason`(`form_data.reason`。無ければ null)を返す。`api/types.ts` の取消用 subject 型に追加する。`resubmission.ts` の取消分岐は `cancellation_reason` を `reason` クエリに渡す。承認者向けの `WorkflowRequestSubjectDetail`(取消の subject の表示)は、「申請内容の理由」(元の休暇。従来の `reason`)と「取消の理由」(`cancellation_reason`)を分けて表示する。
- 未確定・要確認事項: 承認者向け画面の表示ラベル(「取消の理由」)は仮。`ui-interaction-patterns` §2.29 に沿い、実装前にユーザーへ表示名と表示方法を確認する(`AskUserQuestion`)。

### 論点2: E5 — 個別取得 API
- 選択肢: A. 個別 GET を足し、本人の申請以外は404(存在を知らせない)。B. 本人以外は403。C. 足さない(一覧走査のまま)。
- 決定: A(404)。
- 理由: 一覧走査は件数に比例して遅くなる。404 にして他人の申請の存在を漏らさない。所有者チェックの先例は無い(`ShiftSwapRequestController::show`〔:169-171〕は所有者チェックをしていない。既存の問題として `candidates-20261204.md` に E8 として起票する)ので、各 `show` で `$request->user()->id === $leaveRequest->user_id` を確かめて404にする。
- 内容: `GET /paid-leave/requests/{id}`・`/special-leave/requests/{id}`・`/compensatory-leave/requests/{id}`(本人のみ。承認者の閲覧は共通の `/workflow-requests/{id}` を使う)。応答は取消 API と同じ Resource(`->refresh()->load(...)`)。権限は、3種とも `ability:leave:self:read` を新しい `show` のルートに付ける(特別休暇・代休の `mine`〔`routes/api.php:471,498`〕にはルート単体の権限が無く、有給のみ `:431` に付いている。`mine` 側の権限の揃え直しは対象外)。個別 GET のルートは、静的ルート(`mine`・`to-approve`)より後に置く。`frontend/src/api/{paidLeave,specialLeave,compensatoryLeave}.ts` に取得関数、`useLeaveRequestLookup.ts` を個別取得に置き換える。OpenAPI 追加。
- 未確定・要確認事項: なし(権限・順序は上のとおり決定)。

### 論点3: C5 — E2E の日付
- 決定: JST でずれる箇所(`scenario-04`:31,173,313-315、`scenario-06`:39、`scenario-08`:409,410,440,441、`scenario-09`:410、`scenario-13`:91、`scenario-99`:342,346,534)は、`toLocalIsoDate` を使う。`scenario-10:307` も `toLocalIsoDate(tomorrow)` に直す。`scenario-10:351` の日時(`slice(0,16)`)は、`support/date.ts` に `toLocalIsoDateTimeMinutes`(ローカルの `YYYY-MM-DDTHH:mm`)を足して使う。UTC で統一済みの `scenario-07` の `formatDateUtc` と `scenario-08:472` は、UTC のまま(`Date.UTC`・`getUTCDay` で統一されており、ずれない)残す。
- 理由: UTC 統一のコードをローカルの関数に差し替えると壊れる。ずれる箇所だけを直す。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
1. 【E4 backend】`WorkflowRequestController` の取消 subject の builder 3種(`buildPaidLeaveRequestSubject(?string $subjectId, string $type)`:311 と特別休暇・代休の builder :356・:437 付近)は、`subject_id` だけを受け取り `form_data` を持つ `WorkflowRequest` を受け取らないため、署名を `WorkflowRequest`(または `form_data`)を受け取る形に変え、取消用の分岐で `cancellation_reason`(`form_data['reason'] ?? null`)を返す。OpenAPI 更新。テスト: 3種それぞれで取消の申請を作り、取消 subject の `cancellation_reason` が取消の理由で `reason` が元の休暇の理由であること、取消の理由が無い場合は null。
2. 【E4 frontend】`types.ts`・`resubmission.ts`(取消分岐は `cancellation_reason` を渡す)・`resubmission.test.ts`・承認者向けの取消の subject の表示(論点1のラベル確認後)。`LeaveCancelFromResubmission` のテストで、前回の取消の理由が初期値に入ること。
3. 【E5 backend】3種の `show`(本人のみ。他人は404)・ルート・OpenAPI・Feature テスト(本人は取得でき、他人は404、存在しない ID は404、権限が無ければ403)。
4. 【E5 frontend】3つの API の取得関数・`useLeaveRequestLookup.ts` の置き換え(一覧走査の削除)・テスト。
5. 【C5】論点3のとおり。`support/date.ts` に `toLocalIsoDateTimeMinutes`(単体の Vitest は不要。型チェックと lint)。検証: `TZ=Asia/Tokyo` と `TZ=UTC` で `npx tsc` と、直した spec のうち `scenario-04`・`scenario-10` を流す(変えたのは日付の作り方だけで、画面の操作は変えない。全件は流さない)。
6. docs: `docs/09-usecases-paid-leave.md`(取消の再申請・個別取得の記述があれば)、`docs/changesets/candidates-20261204.md`(E4・E5・C5 を完了)。

## 受け入れ条件
- 差戻された取消の申請から「申請し直す」と、取消ダイアログの理由欄に前回の取消の理由が入る(有給・特別休暇・代休。Vitest)。承認者向け詳細で、元の休暇の理由と取消の理由が区別して表示される。
- 休暇3種の個別取得 API が本人の申請を返し、他人の申請は404になる(Feature テスト)。`useLeaveRequestLookup` が一覧を走査せず個別取得を使う。
- `TZ=Asia/Tokyo` でも E2E の日付の作り方が1日ずれない(対象の `toISOString().slice(0,10)` は、UTC 統一済みの `scenario-07`・`scenario-08:472` を除き残らない)。
- backend の全テスト、frontend の全 Vitest・型チェック・lint が PASS し、`scenario-04`・`scenario-10` が PASS する。

## 対象外
- 承認者向けの取消表示の大幅な作り直し(ラベルの追加のみ)。個別取得 API の承認者向け閲覧(共通の `/workflow-requests/{id}` を使う)。
- `scenario-07` の UTC 統一ヘルパーのローカル化。

## 実施順
休暇3種の Controller・routes・テストは `20261205-approval-api-unification` も変更するため、本変更を先に行う(`docs/changesets/release-order-20261205.md`)。

## ドキュメントへの影響
仕様確定事項6のとおり。

## モック・アセット
なし

## 実装対象
backend(`WorkflowRequestController` の取消 subject・休暇3種の `show`・routes・OpenAPI・テスト)、frontend(types・resubmission・LeaveCancelFromResubmission・承認者向けの取消表示・`useLeaveRequestLookup`・api)、E2E の日付ヘルパーと対象 spec。

## 検証方法
`cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`(全件)、`cd frontend && npx vitest run --project unit`・型チェック・lint、`TZ=Asia/Tokyo` と `TZ=UTC` での `npx tsc`、`scenario-04`・`scenario-10` の E2E のみ。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: 重大(承認者 null の許容が連鎖全体に及ぶ→B1 を別の変更セットに分離、`StoredEventCorrector` は過去への挿入ができない→末尾追記に変更、migration での ID 置換は旧整数と code の対応が消える→型変更のみにして運用コマンドで書き換え、`drafted_at` は同一秒で順序が決まらない→`stored_event_id`、再生成の順序の矛盾→`release-order-20261205.md` で固定)と要修正(確認事項の丸投げの解消・E5 の所有者チェックの先例の誤り・E4 の builder の署名・CI の検証手順・規約の原則1の改訂など)を反映した。

## 実装結果
- E4: 取消 subject 3種に `cancellation_reason`(取消の申請の `form_data.reason`。無ければ null)を追加。`reason` は元の休暇の理由のまま。再申請は `cancellation_reason` を初期値にし、承認者画面は「申請内容の理由」「取消の理由」の2行に分割。
- E5: `GET /paid-leave|special-leave|compensatory-leave/requests/{id}`(本人のみ、他人・不在は404、`ability:leave:self:read`、`to-approve` 等の静的ルートの後)を追加。コントローラメソッド名は `showRequest`。`useLeaveRequestLookup` は一覧走査をやめ個別取得に置換し、404 は null に変換して従来の「見つかりません」表示を保つ。
- C5(E2E の日付)は別コミット(2925f4b)で対応済み。
- テスト: backend `LeaveCancellationReasonTest`(5)・`LeaveRequestShowTest`(5)、frontend `useLeaveRequestLookup.test`(6)・`LeaveCancelFromResubmission.test`(3) ほか既存の更新。
- 検証(メインで再実行): backend 全件をCI相当(.env+key:generate+`php artisan test`)で 2582件 PASS、frontend vitest unit 2027件 PASS、tsc エラー0、oxlint エラー0。
- 対象外のまま: E8(ShiftSwap show の所有者チェック欠落)。
