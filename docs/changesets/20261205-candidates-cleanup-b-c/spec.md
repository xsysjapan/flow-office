# 候補 B・C 群のうち、小さく安全に直せるものの是正(B6・B7・B8、C1〜C9)

ステータス: 完了

## 変更要望(原文)
「B系、C系の対応は任せます。必要に応じて質問してください」「A7はそのまま対応をお願いします」(2026-12-05)。質問への回答: B8「担当者の検証のみ」、B6「40日程度で良いです。有給休暇を最終的に使用する用途を想定します。」

## 背景・目的
`candidates-20261204.md` の B・C 群のうち、挙動の穴(B6〜B8)と docs・E2E・UI の整合(C1〜C9)を直す。A7(補正待ちの検出が例外のとき APIを開ける)は現状維持と決定済みで、コードは変えず docs/27 に記述を足す。

## 現状(As-Is)
- B6: `dates` の件数の検証は 3 つの Controller の `validateStoreRequest`(`PaidLeaveController.php:627-642`、`SpecialLeaveController.php:492-498`、`CompensatoryLeaveController.php:293-299`)に `array, min:1` だけ。一方、日付は `LeaveRequestDates::fromInput`/`normalize`(`Domain/Leave/Support/LeaveRequestDates.php:24-47`。3種の Handler・Aggregate が全て通る)と、ワークフローの下書きの `form_data` から読む Reactor(`PaidLeaveRequestOnWorkflowRequestReactor.php:51`、`SpecialLeave…:58`、`Compensatory…:50`)からも入る。frontend は期間を暦日で列挙し非勤務日を除いて送る(`utils/leaveDates.ts:10`、`MySpecialLeavePage.tsx:58-62`)。frontend に上限の事前チェックは無い。
- B7: `WorkflowRequestController::resubmitDraft`(:491-514)。`assertResubmittable` が先に走るため subject 付きの元は422で、候補の経路は到達しない。実在する500は2つ: ①元の申請種別が差戻し後に無効化された場合(`DraftWorkflowRequestHandler::resolveRequestType` の `is_active` 絞りで `InvalidArgumentException`)、②汎用ワークフロー作成(`WorkflowRequestController.php:~470`)の `request_type_code` が `required, string` のみで存在しない code でも同じ例外。`InvalidArgumentException` は `bootstrap/app.php` で変換されない(`DomainRuleException` のみ)。
- B8: `BackOfficeTaskController::bulkAssign` は `exists:users,id` のみで、担当に指定される利用者の権限を確かめない。単件 `assign`(`AssignBackOfficeTaskHandler.php:25-80`)も同じ。ルートは `permission:backoffice_task.execute,any`。`backoffice_task.execute` の scope は `global` のみ(`AccessControlCatalog.php:44`)。タスクの領域(部署と権限の対応)の定義は現行コードに無い。全か無しの一括処理は `BulkItemRunner`(`AssignBackOfficeTasksHandler:34`)が既に実現している。他の bulk 系(`bulkComplete`・`bulk-approve`・`bulk-cancel`・`grants/bulk`・`schedule-entries/bulk-grant`・`assets/bulk`・expense items bulk)は Handler・権限で保護済み(調査済み)。
- C1〜C9: `candidates-20261204.md` の C 群の記述のとおり。行番号は一部ずれている: `docs/16` の「再提出」は `:1012,1013`(月次の `return_comment`・`revert_comment`)、漏れ `docs/09:357,365,510`・`docs/07:257`。`toISOString().slice(0,10)` は `scenario-03:38`・`scenario-17:54` に加えて `e2e/support/api.ts:75,91`。`BulkActionDialog` の `partial` は本番の全呼び出しが `allOrNothing` を明示しているが、`resultMode` の既定が `'partial'`(`BulkActionDialog.tsx:75`)で `BulkActionDialog.test.tsx:21,106` が検証している。`tests/Feature/EventSourcing/Concerns/BuildsReadModelRebuildFixtures.php` に `actingAsEventUser` は未存在。docs/27 に A7(検出の例外のとき止めない)の記述が無い(`CorrectionPendingService.php:68,80` は `catch (Throwable)` → `false`)。

## 設計前提の検証
- 正データ/派生: B6・B8 は入口・Handler の検証、C は docs・テスト・UI のみ。イベント・ReadModel は変えない(原則2への影響なし)。
- 定義と実態: C1〜C3 は docs/16・17 と実装のずれ(実装が正)。ずれの原因は `20261128-returned-is-final`・`20261128-leave-cancellation-request` の docs 更新漏れで、docs を実装に合わせる。
- イベントの意味: 変更なし。
- 原因の分類: B6・B7・B8 は実装の抜け。B6 は入口ごと(Controller・Reactor・将来の MCP)に複製せず、全入口が通る `LeaveRequestDates` に置く(原則9)。B8 の「領域の定義が無い」は設計の欠落で、今回は担当者の検証のみとし領域の定義は見送る(論点4)。C9 は再発防止のテスト基盤。
- 横展開: B6 は有給・特別休暇・代休の3種に同じ上限(共有)。B8 は単件・一括の両方に同じ検証。他の bulk 系に同種の穴は無い(調査済み)。
- 廃止・統合: C7 の `partial` 分岐は、本番の使用箇所が無い(全呼び出しが `allOrNothing` を明示)ことを確かめたうえで削除し、既定を `allOrNothing` に変え、`partial` を検証するテストも削除・書き換える。
- 補正・移行: なし。一覧のページング: なし。項目名の論理名: C6 の `FormField` のラベルは既存のまま(物理名は出さない)。

## 仕様検討

### 論点1: 対象の範囲
- 選択肢: A. B・C 群全部。B. 挙動の穴(B6〜B8)と C 群、B1〜B5 などの設計整理・性能・調査は別変更セット。
- 決定: B。
- 理由: B1(承認要否の判定の移動)・B2(`workflow_requests` の読み取り)・B3(`special_leave_types` の読み取りビュー化)・B4(`request_types` のイベント化)は、イベント・ReadModel・Command の設計変更を伴い、それぞれ独立した変更セットが要る。B5 は補正待ちの仕組み自体が D5 で削除予定。B9・B10 は必要になるまで実装しない、B11 は調査のみ。A 群の変更(A1〜A3)と衝突させないため、B1〜B5 は A 群のリリース後に着手する。
- 未確定・要確認事項: なし

### 論点2: B6 の上限
- 選択肢: A. 31日。B. 40日。C. 93日。D. 366日。
- 決定: B(ユーザー決定「40日程度。有給休暇を最終的に使用する用途を想定」)。`dates` の件数(非勤務日を除いた勤務日の件数)で40件までとし、41件以上は `DomainRuleException`(422、日本語。「一度に申請できるのは40日までです」等)。上限は定数1か所(`LeaveRequestDates`)に置き、有給・特別休暇・代休の3種・全入口(Controller・Reactor)に効く。frontend は日付選択で上限を超える前に件数と上限を表示する。
- 理由: ユーザー決定。上限を Controller の `max` に置くと、ワークフローの下書き経由の入口を迂回できる。
- 未確定・要確認事項: なし

### 論点3: B7 の扱い
- 決定: `resolveResubmissionRequestType` 相当の `InvalidArgumentException` を `DomainRuleException`(422)に変える(`store`(汎用の作成)も同じ経路を通るので同時に直る)。テストで「差戻し後に種別を無効化して再申請」「存在しない `request_type_code` での作成」が422になることを確かめる。
- 理由: 実在する500の経路を再現して塞ぐ。
- 未確定・要確認事項: なし

### 論点4: B8 の範囲
- 選択肢: A. 担当者の検証のみ。B. タスクの領域の定義まで。
- 決定: A(ユーザー決定)。担当に指定される利用者が `backoffice_task.execute` を持つことを、単件・一括の両方の Handler で確かめる(持たなければ `DomainRuleException`。一括は既存の `BulkItemRunner` の全か無し・`bulk_operation_rejected`)。判定は `EffectiveAccessResolver` の既存の判定のうち承認ルートと同じ考え方(スコープは `global` のみの権限のため `hasGlobalPermission` で足りるかを実装時に確認し、足りなければ `20261205-self-approval-requires-permission` のスコープを問わない判定を使う)。「どのタスクを誰が触れるか」(領域の定義)は見送り、`candidates-20261204.md` に新しい候補(E2)として記録する。単件 `changeStatus` の同種の穴も E2 に併記する。
- 理由: ユーザー決定。領域の定義は部署と権限の対応を新設する設計判断で、別の変更セットが要る。
- 未確定・要確認事項: なし

### 論点5: C8 の `intermediate-conflict-resolution.diff`(533行)
- 決定: 残す。変更セットは履歴として残す運用で、競合解消の記録は後で原因を辿る資料になる。
- 未確定・要確認事項: なし

### 論点6: C5 の E2E
- 決定: `randomNextMonthWorkingDate`・`e2e/support/api.ts:75,91` の `toISOString().slice(0,10)` は、ローカル日付(JST)を整形する関数に直す。`scenario-17` のテスト1(種別の作成・無効化・有効化)は Vitest に移して E2E から外す(原則16)。付与日の「今月1日」固定をやめ、実行日に依存しない日付にする。`getByRole('status', { name })` は `exact: true`。`support/ui.ts` の `pickDate` は今日のセルを選べるように直す。
- 理由: 原則16と、日付依存の不安定さの除去。
- 未確定・要確認事項: なし

### 論点7: C6 と C7 の方針
- 決定: C6: 対象4画面のうち、バックエンドが項目キー付きの422を返しているもの(実装時に各画面で確かめる)だけ `FormField` の `error` に出す。項目キーが無い(`DomainRuleException`・`bulk_operation_rejected` の対象ごとの理由)ものは、バックエンドを変えず現状の表示を維持し、`docs/18-ui-guidelines.md` の「今後の課題」に理由付きで記録する。C7: `role=menu` の中の項目でない `<p>`(`AttendanceDayPage.tsx:1492,1497`)はメニューの外(メニューの直前の見出し)に移す。メニューの方針に変更が出るなら docs/18 も更新する。
- 理由: 項目キーの無いエラーを `error` に配線しても受け皿が無い。バックエンドの返し方の統一は `api-design` の別の判断。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
1. B6: `LeaveRequestDates::normalize`(または入口の `fromInput`)に上限40件を置き、3種の全入口に効かせる。Controller の `validateStoreRequest` には置かない。frontend の日付選択で上限と件数を表示する(`LeaveTargetDates.tsx`・`utils/leaveDates.ts`)。
2. B7: 論点3のとおり。
3. B8: 論点4のとおり。担当者の検証は `AssignBackOfficeTaskHandler` と `AssignBackOfficeTasksHandler`(の項目処理)に置く。
4. C1: `docs/16` に `cancellation_workflow_request_id`・`cancellation_status`(休暇3種の申請の表)、`attendance_day_leaves.cancellation_status`、`leave_request_workflow_links.purpose` を追記。
5. C2: `docs/17` の `*_resubmitted`(旧イベント。現行コードは生成しない)を「過去のイベントとして読めるだけで新規には記録しない」に、`paid_leave_request.cancelled` の説明から「差戻しからの取消」を除く。
6. C3: 「再提出」の古い記述を、休暇は「再申請(新しい申請)」、月次は「提出」に揃える。対象は `grep -n 再提出 docs/*.md` の結果(`docs/09:264,343,357,365,385,395,510`・`docs/07:257,338,683`・`docs/11:140`・`docs/16:1012,1013` を含む)。完了条件は、結果が0件、または意図して残す記述(旧イベント名など)だけであること。
7. C4: `docs/27` 3.15(唯一の手順)に「frontend を同じリリースで配置する(先に backend だけを上げない)」を書き、配備でも frontend を同時に配置すると明記する。3.12〜3.14(履歴扱いの節)には3.15への参照だけを足す。
8. C5・C6・C7: 論点6・7のとおり。C7 は `BulkActionDialog` の `partial` 分岐・既定値・`partial` のテストを整理する。
9. C8: `20261128-period-leave-request/spec.md` の「(設計レビューの後に確定する)」と未解決の記述を実装の確定内容に更新する(履歴は「レビュー履歴」に追記し、消さない)。
10. C9: `BuildsReadModelRebuildFixtures.php` に `actingAsEventUser()`(`Sanctum::actingAs($admin, ['*'])` を包む)を足し、HTTP を使う作り直し系のテストで `actingAs()` の互換処理を使っている箇所を置き換える。
11. A7: コードは変えない。`docs/27` に「補正待ちの検出が例外になったときは補正待ちでないとして API を開ける(全 API を503にしないための現状維持。安全側に止める変更は運用で判断)」を1行足す。

### テストケース
- B6: `LeaveRequestDates` の単体で40件ちょうど・41件。有給・特別休暇・代休それぞれの Controller の422、承認要・不要の経路(ワークフローの下書き経由の Reactor を含む)で41件が通らないこと。
- B7: 差戻し後に種別を無効化した再申請→422、存在しない `request_type_code` での作成→422。
- B8: 担当者が `backoffice_task.execute` を持たない(単件・一括)→422で何も変わらない、持つ→従来どおり、一括の一部が不適格→全体が `bulk_operation_rejected`、存在しない id、100件の境界(既存)。
- C9: 作り直し系の HTTP テストが `actingAsEventUser()` を使う。

## 受け入れ条件
- 期間申請に41日以上の `dates` を送ると、休暇3種・全入口で422になり、40日は通る。frontend の日付選択に上限が表示される。
- 担当者が `backoffice_task.execute` を持たないとき、単件・一括の担当変更が422で何も変わらない。
- B7 の2経路が500でなく422になる。
- C1〜C4・C8 の docs・変更セットが実装と一致している(`grep -n 再提出` が0件または意図した残存のみ、docs/27 に A7 の記述がある)。
- C5・C6・C7・C9 の変更した frontend の Vitest、変えた画面を通る E2E spec、関連するバックエンドのテストが全てPASSする。

## 対象外
B1〜B5(設計整理。リリース後に別変更セット)、B8 のタスクの領域の定義(E2)、B9〜B11、D 群、A7 のコード変更、C8 の diff の削除、バックエンドの項目キー付きエラーの統一。

## ドキュメントへの影響
`docs/16`・`docs/17`・`docs/09`・`docs/07`・`docs/11`・`docs/27`、`docs/changesets/20261128-period-leave-request/spec.md`、`docs/18-ui-guidelines.md`(C6 の見送りの記録・C7 の方針)、`docs/09`・`docs/12` 等の期間申請の上限の記述(該当する章)、`candidates-20261204.md`(対応済み・見送り・E2 の追加)。

## モック・アセット
なし

## 実装対象
`backend/app/Domain/Leave/Support/LeaveRequestDates.php`、`backend/app/Domain/Workflow/Handlers/DraftWorkflowRequestHandler.php`、`backend/app/Domain/BackOffice*/Handlers/Assign*`(実際のパスは実装時に特定)、`backend/tests`、`frontend/src`(日付選択・C6・C7 の各ページ・`BulkActionDialog`)、`frontend/e2e`(scenario-03・17・support/{api,ui}.ts)、上記 docs。

## 検証方法
`cd backend && php artisan test --filter='Leave|PaidLeave|SpecialLeave|Compensatory|BackOffice|Workflow|ReadModelRebuild'`、`cd frontend && npx vitest run`、変えた画面を通る E2E spec のみ。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: ①B8 の再利用元が無い・領域の定義が無い → ユーザーに確認し「担当者の検証のみ」に変更、領域は候補E2へ。②他の bulk 系の grep 結果 → 現状に反映。③B6 の上限を Controller に置くと迂回される・93日の定義 → `LeaveRequestDates` に置き、ユーザー決定の40件(勤務日の件数)に変更、frontend の表示を追加。④B7 の再現経路が誤り → 実在する2経路に修正。⑤C3 の行番号・漏れ → `grep -n` を完了条件に。⑥C5 に `support/api.ts` を追加。⑦C7 の `partial` はテスト・既定値が残る → 整理を確定事項に。⑧C6 は対象ごとに前提が違う → 論点7で項目キー付きのものだけに。⑨C9 の受け入れ・A7 の docs の作業 → 確定事項10・11、検証コマンドに `Leave` を追加。⑩C4 は履歴扱いの節と矛盾 → 3.15 に置き、3.12〜3.14 は参照だけ。

## 実装結果

コミット: cba3af7(B6〜B8・C1〜C4・C8・C9・A7 docs)、930531c(B6 表示・C5〜C7)。
変更: `LeaveRequestDates::MAX_DATES=40`(全入口・DomainRuleException)、`DraftWorkflowRequestHandler` の `InvalidArgumentException`→422、`AssignBackOfficeTaskHandler` の担当者検証(一括は既存の `BulkItemRunner` の全か無し)、`actingAsEventUser()`、docs 16・17・09・07・10・11・29・27・18・変更セット20261128-period-leave-request、frontend の上限表示(`LeaveTargetDates`・`leaveDates`)、E2E の日付(`e2e/support/date.ts`・`api.ts`・`ui.ts`・scenario-03・17、scenario-17 テスト1 を Vitest へ)、`FormField` の error(手動付与2画面・一括取消の理由・取消ダイアログの理由欄)、`AttendanceDayPage` のメニュー、`BulkActionDialog` の `partial` 削除。
backend 全件(CI条件: `.env`コピー+key:generate+ファイルsqlite+`php artisan test --parallel`)2712件すべてPASS、frontend `npx vitest run --project=unit` 209ファイル・2019件PASS、`npx tsc -b`・`npx oxlint` エラー0。
E2E: `scenario-03`(3件)・`scenario-17`(1件)をローカルで実行しPASS。
受け入れ条件: 41件で422・40件は通る=`LeaveRequestDatesLimitTest`ほか、担当者の権限=`BackOfficeTaskAssignTest`・`BackOfficeTaskBulkOperationsTest`、B7 の2経路=`WorkflowRequestReturnedIsFinalTest`、docs の整合=`grep -n 再提出`(残りは履歴の2件)。
spec と違えた点・未解決: ①B8 の検証は単件 Handler にのみ置き、一括は1件ずつ dispatch するため `bulk_operation_rejected` で全か無し(spec の意図どおり)。②C6 のうち項目キーが無いもの(`DomainRuleException`・`bulk_operation_rejected`)は現状維持し docs/18 の「今後の課題」に記録。③`BulkActionDialog` の `resultMode` prop は互換のため残した(中身なし。次の変更で呼び出し9箇所とともに削除を判断)。④`toISOString().slice(0,10)` が `scenario-07/08/09/10` に残る(spec 範囲外)。⑤手動付与の項目キー422が、ダイアログの一覧と項目の下で二重に見える。
