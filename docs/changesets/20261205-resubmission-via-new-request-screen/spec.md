# 差し戻された申請の「申請し直す」を、同じ項目を設定した新規申請画面への遷移にそろえる(候補 A4・A5)と、`correction-pending:recheck` の削除(A6)

ステータス: 完了

## 変更要望(原文)
「A4、A5:再申請の場合はデフォルトで同じ項目を設定した新規申請画面に遷移させてください」「A6:機能が不要ならば削除してください」(2026-12-05)。追加の回答: 汎用申請の添付は「新画面で元の添付を引き継ぐ」。

## 背景・目的
差戻しは申請の最終の結果で、再申請は新しいワークフロー(`20261128-returned-is-final`)。申請の種類によって「申請し直す」の挙動がばらつき(画面遷移/APIで下書き作成)、差し戻された取消の申請では必ず422になる(A4)。A5 は同じ差戻しから何度でも申し直せる点。A6 は CLI のみの運用コマンドで、不要なら削除する。

## 現状(As-Is)
- `frontend/src/pages/workflow/WorkflowRequestDetailPage.tsx:248-272`: 差戻し(`returned`)かつ申請者に「申請し直す」。`utils/resubmission.ts:13-53` の `resubmissionPath(request)` が文字列なら遷移(クエリ `resubmissionOf` と元の項目)、`null` のときだけ `resubmitDraft`(`POST /workflow-requests/{id}/resubmit-draft`)。`!subject` のとき最初に `null`(:15-16)。
  - 新規申請画面へ遷移する: 有給・特別休暇・代休(`/paid-leave` 等。`MyPaidLeavePage:68-90,161` 等が初期値を受け `resubmission_of` を送る)、月次勤怠(`/attendance/months/{ym}?resubmissionOf=`)、経費(既存の経費の詳細 `/expenses/{id}?resubmissionOf=`。業務レコードを再提出する画面で、新規作成画面ではない)。
  - 振替休日: `resubmissionPath` に `shift_swap_request` の分岐(:44)があるが、`WorkflowRequestController::show` の `match`(:194-201)に `shift_swap_request` の分岐が無く `subject` が null になるため、そこに到達せず `resubmitDraft` に落ちて422になる見込み(実機での確認は未実施。`resubmission.test.ts:61-62` は手作りの `subject` でしか確かめていない)。
  - `null`(=API): 取消(`*_cancellation`。バックエンドが subject 付きの元を `sameKind` で弾き必ず422)、汎用申請、備品の貸出(`subject_type`・`subject` が null)。
- 汎用の新規申請画面 `WorkflowRequestNewPage`: クエリで受けるのは `type`・`title`・form_schema の各 key だけ(`resubmissionOf`・承認者は受けない)。添付の UI は無く、`handleSave`(:99-114)は `POST /workflow-requests` で下書きを作り、「提出して保存」なら続けて提出し、`/requests/{id}` に遷移する(添付は下書き作成後に詳細画面で扱う)。種別のセレクト(:123)がある。`CreateWorkflowRequestInput`(`api/workflowRequests.ts:45-50`)は `resubmission_of` を送れないが、バックエンド `POST /workflow-requests` は受ける(`WorkflowRequestController.php:474,483`)。
- backend: `DraftWorkflowRequestHandler.php:41-43,77-103`(`assertResubmittable`: 同じ申請者・`returned`・同じ種類=`sameKind`は申請種別コードの一致。`DraftWorkflowRequestHandler.php:94-96`)。添付は `Attachment/Reactors/CopyAttachmentsOnResubmissionDraftedReactor`(`WorkflowRequestDrafted.resubmissionOf` を購読し元の添付を全て複製。`store` も同じ `DraftWorkflowRequest` を通るため `POST /workflow-requests` + `resubmission_of` でも動く見込み)。添付必須の判定は `SubmitWorkflowRequestHandler.php:54`。
- 取消の申請の作成: `POST /{kind}/requests/{id}/cancellation-requests`(`PaidLeaveController.php:790-820`、`SpecialLeaveController.php:661`、`CompensatoryLeaveController.php:461`)は `approver_user_id` と `reason` だけを受け、`resubmission_of` は受けない。取消の申請の詳細 API の subject(`buildPaidLeaveRequestSubject`、`WorkflowRequestController.php:311-337`)は `subject.id`(元の休暇の申請ID)・`dates`・`leave_type`・`reason` を返す(`types.ts:469-488`)。承認者は `request.approver`。`LeaveCancelDialog` を持つ画面は `AttendanceDayPage`・`MyPaidLeavePage`・`MySpecialLeavePage`・`MyCompensatoryLeavePage`。
- `correction-pending:recheck`: `Console/Commands/RecheckCorrectionPendingCommand.php`(`CorrectionPendingService::forget()` のあと `isPending()` を表示するだけ。データは書かない。スケジューラ登録なし)。自動の判定は別にあり(`routes/console.php:27-28` の skip・`BlockDuringReadModelRebuild`・TTL 60秒・検出器の版による完了記録の無効化)、移行の成功時(`MigrateReleaseCommand:95`)と管理画面の運用コマンド終了時(`AdminCommandRunner:94`)に `forget()` される。ただし全検出器が0の完了記録は検出器の版が変わらない限り再走査されず、旧コードへのロールバック後や `stored_events` の復元後に再判定する手段は recheck だけである(`CorrectionPendingService.php:24-28`)。使用箇所: テスト `CorrectionPendingCompletionTest.php:114-120`(完了記録が永続化され `forget()` で再判定されることを確かめる唯一のテスト)、`docs/27-release-runbook.md:229,239-242,639,645,646,715,723-725`、`CorrectionPendingService.php:24`、`docs/changesets/20261129-migration-review-fixes/spec.md:68`(「recheck を管理画面に出すか」が未確認として残る)、`docs/changesets/README.md`・`candidates-20261204.md` の記述。
- 既存テスト・E2E: `WorkflowRequestDetailPage.test.tsx:281-291`(旧挙動)、`utils/resubmission.test.ts`、`tests/Feature/Workflow/WorkflowRequestReturnedIsFinalTest.php:53-94`、`tests/Feature/Asset/AssetLoanRequestTest.php:328`、E2E `scenario-99-additional.spec.ts:74-86`(旧挙動=下書き画面が開く、「前回の差戻しの理由」が出る、「提出する」で提出)。
- docs: `docs/09:354-379`、`docs/10:97,103`、`docs/34:163`。

## 設計前提の検証
- 正データ/派生: 再申請は元の申請を指す `resubmission_of`(ワークフロー側の事実)だけで連携し、元の入力値はクエリ・画面状態で運ぶ(コピーを新たな正データとして持たない)。
- 定義と実態: docs/10:103「差戻しには『申請し直す』を出す」は取消には当てはまらない(docs/09:377: 取消の申請の差戻しは承認済みのまま残り、新しい取消の申請は新しいワークフロー)。振替休日の「遷移済み」は、実 API の形では成立していない可能性がある(上記)。
- イベントの意味: 変更なし。新しいイベントなし。
- 原因の分類: A4 は実装のミス(取消の分岐漏れ)。振替休日は `show` の subject 欠落(実装のミス)。一貫性の欠如は「再申請の入口が種類ごとに2方式ある」ことで、新規申請画面への遷移に統一する(ユーザー決定)。
- 横展開: 休暇3種・月次・経費は変更なし。取消は3種で同じ扱い(`ui-interaction-patterns` §2.25)。振替休日は `show` の subject を直す。汎用申請を新方式にする。備品の貸出は例外(論点3)。
- 廃止・統合: `resubmit-draft` は備品の貸出向けに残す。`correction-pending:recheck` は廃止(論点6。使用箇所は全て本変更で除く)。
- 補正・移行の実行経路: recheck は補正・移行を行わない確認用コマンドで、管理画面に出す必要も無い。
- 一覧のページング: 一覧の新設なし。項目名の論理名: 新しい項目なし(遷移先の既存画面の項目をそのまま使う)。

## 仕様検討

### 論点1: 「申請し直す」の統一方式(A4・A5)
- 選択肢: A. 全て新規申請画面へ遷移(元の項目・承認者を初期値に)。B. 現状のまま(種類ごとにAPI/遷移が混在)。
- 決定: A(ユーザー決定)。
- 理由: 再申請は新しいワークフローで、本人が内容を見直してから提出できる。下書きを作る API 呼び出しだけで済ませると、見直さないまま作られた下書きが残る。
- 未確定・要確認事項: なし

### 論点2: 取消の申請(`*_cancellation`)の差戻し(A4)
- 選択肢: A. 休暇の画面(`My{Paid,Special,Compensatory}LeavePage`)の取消のダイアログ(`LeaveCancelDialog`)を、元の理由・承認者を入れた状態で開く。取消の申請に `resubmission_of` は持たせない(元の差戻しとは別の新しいワークフロー。docs/09:377)。B. 取消の申請にも `resubmission_of` を渡す(3つの Controller・OpenAPI の改修)。C. ボタンを出さない。
- 決定: A。遷移先は、取消の対象の休暇の画面(有給なら `/paid-leave`、特別休暇なら `/special-leave`、代休なら `/compensatory-leave`)に `?cancelRequest={subject.id}&reason=&approver=` を付けて開き、画面が対象の休暇の申請の取消ダイアログを初期値付きで開く。元の休暇が取消できない状態(管理者の取消で取消済み、承認設定の変更、取消の申請中、締め済み)のときは、ダイアログを開かず、画面上部に押せない理由(日本語)を出す。
- 理由: ユーザーの指示(同じ項目を設定した新規申請の画面)。取消の申請を作る画面は休暇の画面のダイアログで、docs/09:377 の「休暇の画面の『取消を申請する』から」と一致する。取消は元の休暇の承認結果を変えない別の申請であり、`resubmission_of` で結ぶ必要は無い(B は改修範囲が大きい)。
- 未確定・要確認事項: なし

### 論点3: 汎用申請・備品の貸出・振替休日
- 選択肢: A. 汎用は `/requests/new` を拡張。備品は専用画面が無いため `resubmit-draft` を残す。振替休日は `WorkflowRequestController::show` に `shift_swap_request` の subject を足して既存の遷移を効かせる。B. 備品も新しい画面を作る。
- 決定: A。`resubmissionPath` は備品を `subject_type`・`subject` が null のときの明示的な例外(`null`)として扱い、他の subject 種別が将来増えたとき黙って API 経路に落ちないよう、未知の `subject_type` でテストが失敗する形にする。
- 理由: 備品の「借りる」は詳細画面内の小さな操作で、専用の新規画面が無い。画面を新設する範囲の拡大は避け、例外を docs に明記する。
- 未確定・要確認事項: なし

### 論点4: 汎用申請の新規画面の仕様(添付・種別・差戻し理由)
- 選択肢(添付): A. 新規画面で元の添付を引き継いで表示し、提出時に `resubmission_of` を送って既存の Reactor が複製する(ユーザー選択)。B. 引き継がない。
- 決定: A。ただし新規画面は添付をその場で操作できないため、元の添付は「元の申請の添付N件(名前の一覧)を引き継ぎます」と読み取り専用で表示し、外す操作は設けない(差戻しの添付は元の申請の事実であり、そのまま引き継ぐ)。複製は `POST /workflow-requests`(`resubmission_of` 付き)の下書き作成時に行われ、同じリクエストで続けて提出する場合も添付必須の判定に間に合うことをテストで確かめる。種別は `resubmissionOf` 付きでは固定(セレクトを無効にし、`sameKind` の422を避ける)。「前回の差戻しの理由」を新規画面にも表示する(元の申請が `returned`・本人のときだけ。そうでなければ通常の新規画面)。
- 理由: ユーザー選択(添付を引き継ぐ)。添付を外す機能は別の仕様が要り今回の範囲外。種別を変えると別の申請になり再申請ではない。
- 未確定・要確認事項: なし

### 論点5: 同じ差戻しからの再申請の回数(A5)
- 選択肢: A. 何度でも許す(現状)。B. 元ごとに1回。
- 決定: A。
- 理由: 再申請は新しいワークフローで、元の差戻しは最終の結果のまま。画面遷移方式では提出するまで何も作られず、重複が生じるのは提出時のみで、提出は申請者本人の判断。元ごとの制限を付けると、再申請を取り下げた後に申し直せなくなる。
- 未確定・要確認事項: なし

### 論点6: `correction-pending:recheck`(A6)
- 選択肢: A. 削除し、代替の手順を docs/27 に残す。B. 管理画面の運用コマンドに出す。
- 決定: A(ユーザー指示「不要なら削除」。不要と判断した根拠: 自動の判定は recheck なしで動き、移行の成功時・運用コマンド終了時に完了記録が自動で消え、旧形式のイベントを新たに作る経路が現行コードに無い)。ただし、ロールバック後・`stored_events` の復元後には完了記録が残るため、docs/27 の該当手順(S5・S12・(d)・(e))に「完了記録を消して再判定する」代替の手順(`php artisan tinker` で `CorrectionPendingService::forget()` を呼ぶ)を書く。`CorrectionPendingCompletionTest` は `forget()` を直接呼ぶ形に書き換えて残す(完了記録の永続化と再判定の回帰テスト)。
- 理由: 手順の欠落を作らずに、不要な CLI だけを除く。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
1. `utils/resubmission.ts`: `resubmissionPath` が全種類(汎用・`*_cancellation` を含む)で遷移先を返す。`null` を返すのは備品の貸出(`subject_type` が null)のみ。取消の遷移先は論点2。
2. 汎用申請: `/requests/new?type=&resubmissionOf=&approver=&...form_schemaのkey` を受け、`WorkflowRequestNewPage` が元の申請の `form_data`・承認者・添付名の一覧・前回の差戻し理由を表示する(種別は固定)。`CreateWorkflowRequestInput` に `resubmission_of` を足して送る。
3. 取消: `My{Paid,Special,Compensatory}LeavePage` が `cancelRequest`・`reason`・`approver` のクエリを受けて取消ダイアログを初期値付きで開く。取消できない状態のときは理由を画面に出す。取消の申請の `resubmission_of` は扱わない。
4. 振替休日: `WorkflowRequestController::show` の `match` に `shift_swap_request` を足し、`subject`(対象日・振替先日・理由)を返す。`resubmissionPath` のテストは実 API の形(subject をバックエンドの応答の形)で書く。
5. backend の `resubmit-draft` と `assertResubmittable` は備品の貸出向けに残す。
6. `RecheckCorrectionPendingCommand` を削除し、`CorrectionPendingCompletionTest` を `forget()` を直接呼ぶ形に書き換える。`docs/27` の `:229,239-242,639,645,646,715,723-725`(記録が消える契機の列挙 :724 を含む)から recheck を除き、代替の手順を書く。`CorrectionPendingService` の docブロックを直す。`20261129-migration-review-fixes/spec.md:68`・`docs/changesets/README.md`・`candidates-20261204.md` の recheck の記述を「削除済み」に直す。
7. 遷移後の画面に「差し戻された申請を元にしています」を表示する(既存の休暇画面の表示があれば再利用)。

### テストケース
- Vitest: `resubmissionPath` が種類ごとの遷移先を返す(取消3種・汎用・振替・備品は null)。`WorkflowRequestDetailPage.test.tsx` を新方式の期待値に書き換える。`WorkflowRequestNewPage` が `resubmissionOf` で初期値・添付名・差戻し理由を表示し、種別が固定で、提出時に `resubmission_of` を送る。休暇3種の画面が `cancelRequest` クエリで取消ダイアログを初期値付きで開く/取消できない状態で理由を出す。
- PHPUnit: 汎用の `POST /workflow-requests`(`resubmission_of` 付き)で元の添付が複製される(元に添付が無ければ0件)、同じ申請で続けて提出しても添付必須が満たされる、種別が違うと422、`returned` でない・他人の申請は422、同じ元から2回提出できる。振替休日の `show` が subject を返す。
- 補正待ち: `CorrectionPendingCompletionTest` が recheck なしでPASS(`forget()` の直接呼び出しで再判定)。
- E2E: `scenario-99-additional.spec.ts:74-86` を新方式(新規申請画面に遷移し、内容・差戻し理由が入り、提出できる)に書き換える。

## 受け入れ条件
- 差し戻された申請(汎用・休暇3種・振替・月次・経費・取消3種)で「申請し直す」を押すと、元の項目が入った新規申請の画面に遷移し、提出すると新しいワークフローができる。取消の差戻しでも、振替休日でも422にならない。
- 汎用申請の再申請で元の添付が引き継がれ、添付必須の申請も再申請できる。
- 備品の貸出の再申請は従来どおり動く。
- `correction-pending:recheck` がコード・テスト・docs から除かれ、docs/27 に代替の手順があり、関連テストがPASSする。

## 対象外
備品の貸出専用の新規画面、取消の申請への `resubmission_of`、添付を外す機能、再申請の回数制限、`resubmit-draft` の廃止、B7(別変更セット `20261205-candidates-cleanup-b-c`)、補正待ちの検出器の変更。

## ドキュメントへの影響
`docs/09-usecases-paid-leave.md`(取消の再申請の導線)、`docs/10-usecases-workflow.md`(再申請の方式・備品の例外・表の書き換え)、`docs/34-usecases-asset-management.md`、`docs/18-ui-guidelines.md`(再申請の遷移)、`docs/27-release-runbook.md`(recheck の削除と代替手順)、`docs/changesets/20261129-migration-review-fixes/spec.md`・`docs/changesets/README.md`・`candidates-20261204.md`(recheck の記述)。

## モック・アセット
なし

## 実装対象
`frontend/src/{utils/resubmission.ts, pages/workflow/WorkflowRequestDetailPage.tsx, pages/workflow/WorkflowRequestNewPage.tsx, api/workflowRequests.ts, pages/{paidLeave,specialLeave,compensatoryLeave}/My*LeavePage.tsx, components/LeaveCancelDialog}` と test・story、`backend/app/Http/Controllers/Api/WorkflowRequestController.php`(`show`)、`backend/app/Console/Commands/RecheckCorrectionPendingCommand.php`(削除)、`backend/app/Services/EventSourcing/CorrectionPendingService.php`(docブロック)、`backend/tests/Feature/{Workflow,EventSourcing,ShiftSwap}`、`frontend/e2e/scenario-99-additional.spec.ts`。

## 検証方法
`cd frontend && npx vitest run src/utils src/pages/workflow src/pages/paidLeave src/pages/specialLeave src/pages/compensatoryLeave src/components/LeaveCancelDialog`、`cd backend && php artisan test --filter='Workflow|CorrectionPending|Attachment|AssetLoan|ShiftSwap'`、変えた画面を通る E2E spec のみ。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: ①取消の再申請は backend が `resubmission_of` を受けない → 論点2で「取消は `resubmission_of` を持たない新しい申請」と決め、遷移先・状態判定を具体化。②振替休日は `show` の subject 欠落で実は壊れている → 論点3・確定事項4に追加し、現状記述を修正。③汎用の添付を新規画面で扱えない → 論点4で「読み取り専用で表示し複製は提出時」と明記し、添付必須の順序をテスト化。④種別変更で422 → 種別を固定。⑤E2E・`DetailPage.test` の書き換え、差戻し理由の表示 → 確定事項・テストに追加。⑥取消ダイアログを開く条件・遷移先 → 論点2。⑦recheck の削除根拠が弱い(ロールバック・復元後の再判定) → 論点6を「削除+代替手順+テスト書き換え」に変更し、docs/27 の列挙・他の変更セット・README の記述を追加。
- 取消の subject の情報は詳細 API に足りる(調査済み)ため、「不足なら API に足す」の留保は削除した。

## 実装結果

コミット: 8a734a7(backend・docs)、09e9e7d(frontend)。
変更: `WorkflowRequestController::show` に `shift_swap_request` の subject、`RecheckCorrectionPendingCommand` 削除(`CorrectionPendingCompletionTest` は `forget()` 直接呼びに書き換え、docs/27 に tinker の代替手順)、`resubmissionPath` を全種類に拡張(取消3種は `?cancelRequest=&reason=&approver=`、汎用は `/requests/new?...&resubmissionOf=`、備品のみ null、未知の種別は例外)、`WorkflowRequestNewPage`(元の form_data・承認者・差戻し理由・添付名・種別固定・`resubmission_of` 送信)、休暇3画面の取消ダイアログ初期値付き起動(`LeaveCancelFromResubmission`・`ResubmissionBanner`・`useLeaveRequestLookup`)、E2E `scenario-99` §5-1 の書き換え。docs: 09・10・27・34・18・他の変更セット(recheck の記述)。
テスト: `WorkflowRequestReturnedIsFinalTest` に汎用の再申請4件、`ShiftSwapRequestTest` の show、Vitest(resubmission・DetailPage・NewPage・休暇3画面・LeaveCancelDialog)。backend 全件(CI条件: `.env`コピー+key:generate+ファイルsqlite+`php artisan test --parallel`)2712件すべてPASS、frontend `npx vitest run --project=unit` 209ファイル・2019件PASS、`npx tsc -b`・`npx oxlint` エラー0。
E2E: `scenario-99` §5-1(再申請)PASS(上記のとおり実行)。
受け入れ条件: 全種類で新規申請画面へ遷移=Vitest(resubmissionPath の種類別・DetailPage)・E2E §5-1、汎用の添付引き継ぎと添付必須=PHPUnit、備品は resubmit-draft のまま=既存 AssetLoanRequestTest、recheck の除去=grep と CorrectionPendingCompletionTest。
spec と違えた点・未解決: ①取消の subject に前回の取消の理由が無く、`reason` は元の休暇の理由を渡している(取消の理由を引き継ぐには backend の subject への追加が要る。候補 E4)。②休暇の申請の個別取得 API が無く、`useLeaveRequestLookup` が自分の申請一覧を探す(件数が多いと遅い。個別 GET の追加を候補 E5)。③`docs/18` への影響は追記済み。
