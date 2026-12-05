# 差し戻された申請の「申請し直す」を、同じ項目を設定した新規申請画面への遷移にそろえる(候補 A4・A5)と、`correction-pending:recheck` の削除(A6)

ステータス: 検討中

## 変更要望(原文)
「A4、A5:再申請の場合はデフォルトで同じ項目を設定した新規申請画面に遷移させてください」「A6:機能が不要ならば削除してください」(2026-12-05)

## 背景・目的
差戻しは申請の最終の結果で、再申請は新しいワークフロー(`20261128-returned-is-final`)。申請の種類によって「申請し直す」の挙動がばらつき(画面遷移/APIで下書き作成)、差し戻された取消の申請では必ず422になる(A4)。A5 は同じ差戻しから何度でも申し直せる点。A6 は CLI のみの運用コマンドで、不要なら削除する。

## 現状(As-Is)
- `frontend/src/pages/workflow/WorkflowRequestDetailPage.tsx:248-272`: 差戻し(`returned`)かつ申請者に「申請し直す」。`utils/resubmission.ts:13-53` の `resubmissionPath(request)` が文字列なら遷移(クエリ `resubmissionOf` と元の項目)、`null` のときだけ `resubmitDraft`(`POST /workflow-requests/{id}/resubmit-draft`)で下書きを作り `/requests/{id}` へ。
  - 新規申請画面へ遷移済み: 有給・特別休暇・代休(`/paid-leave` 等。`MyPaidLeavePage:68-90,161` 等が初期値を受け `resubmission_of` を送る)、振替休日(`AttendanceDayPage` のクエリ)、月次勤怠(`/attendance/months/{ym}?resubmissionOf=`)、経費(既存の経費の詳細 `/expenses/{id}?resubmissionOf=`)。
  - `null`(=API): 取消(`*_cancellation`。バックエンドが subject 付きの元を `sameKind` で弾き必ず422)、汎用申請(`/requests/new` は `type`・`title`・form_schema の各 key しかクエリで受けず、`resubmissionOf`・承認者・添付を受けない。`CreateWorkflowRequestInput`(`api/workflowRequests.ts:45-50`)は `resubmission_of` を送れないが、バックエンド `POST /workflow-requests` は `resubmission_of` を受ける `WorkflowRequestController.php:474,483`)、備品の貸出(専用の新規画面が無く、`AssetDetailPage` の「借りる」から作る)。
- backend: `DraftWorkflowRequestHandler.php:41-43,77-103`(`assertResubmittable`: 同じ申請者・`returned`・同じ種類。回数の制限なし)。添付は `Attachment/Reactors/CopyAttachmentsOnResubmissionDraftedReactor` が `resubmissionOf` 付きの drafted で複製。
- `correction-pending:recheck`: `Console/Commands/RecheckCorrectionPendingCommand.php`(`CorrectionPendingService::forget()` のあと `isPending()` を表示するだけ。データは書かない。スケジューラ登録なし)。自動の判定は別にあり(`routes/console.php:27-28` の skip・`BlockDuringReadModelRebuild`・TTL 60秒・検出器の版による完了記録の無効化)、移行の成功時(`MigrateReleaseCommand:95`)と管理画面の運用コマンド終了時(`AdminCommandRunner:94`)に `forget()` される。使用箇所: テスト `tests/Feature/EventSourcing/CorrectionPendingCompletionTest.php:114,118`、`docs/27-release-runbook.md:229,239-242,645,646,715,723-725`、`CorrectionPendingService.php:24` の docブロック。
- docs: `docs/09:354-379`(休暇の共通ルールと取消の申請)、`docs/10:97,103`、`docs/34:163`(備品は「複製した新しい下書き」)。

## 設計前提の検証
- 正データ/派生: 再申請は元の申請を指す `resubmission_of`(ワークフロー側の事実)だけで連携し、元の入力値はクエリ・画面状態で運ぶ(コピーを新たな正データとして持たない)。
- 定義と実態: docs/10:103「差戻しには『申請し直す』を出す」は取消には当てはまらない(docs/09:377: 取消の申請の差戻しは承認済みのまま残り、新しい取消の申請は新しいワークフロー)。
- イベントの意味: 変更なし(新しいイベントなし)。
- 原因の分類: A4 は実装のミス(取消の分岐漏れ)。一貫性の欠如は「再申請の入口が種類ごとに2方式ある」ことで、新規申請画面への遷移に統一する(ユーザー決定)。
- 横展開: 休暇3種・振替・月次勤怠・経費は対応済みで変更なし。取消は有給・特別休暇・代休の3種で同じ扱いにそろえる(`ui-interaction-patterns` §2.25)。汎用申請を新方式にする。備品の貸出は論点3。
- 廃止・統合: 論点3の結果、`resubmit-draft` は備品の貸出向けに残す(使用箇所を洗い出し済み。下記)。`correction-pending:recheck` は廃止(使用箇所は上記のとおり全て本変更で除く)。
- 補正・移行の実行経路: recheck は補正・移行を行わない確認用コマンドで、管理画面に出す必要も無い(論点4)。
- 一覧のページング: 一覧の新設なし。項目名の論理名: 新しい項目なし(遷移先の既存画面の項目をそのまま使う)。

## 仕様検討

### 論点1: 「申請し直す」の統一方式(A4・A5)
- 選択肢: A. 全て新規申請画面へ遷移(元の項目・承認者を初期値に)。B. 現状のまま(種類ごとにAPI/遷移が混在)。
- 決定: A(ユーザー決定)。
- 理由: 再申請は新しいワークフローで、本人が内容を見直してから提出できる。下書きを作る API 呼び出しだけで済ませると、見直さないまま作られた下書きが残る。
- 未確定・要確認事項: なし

### 論点2: 取消の申請(`*_cancellation`)の差戻し(A4)
- 選択肢: A. 休暇の画面の取消のダイアログ(`LeaveCancelDialog`)を、元の理由・承認者を入れた状態で開く(新規申請画面に当たるもの)。B. ボタンを出さない。
- 決定: A。
- 理由: ユーザーの指示(再申請は同じ項目を設定した新規申請画面)。取消の申請を作る画面は休暇の画面のダイアログで、docs/09:377 の「休暇の画面の『取消を申請する』から」とも一致する。
- 未確定・要確認事項: なし(実装時の確認: 取消の申請の詳細が元の休暇の日付・種別を引ける情報を持つか。不足ならAPIの応答に足し、本 spec に追記する)

### 論点3: 汎用申請・備品の貸出
- 選択肢: A. 汎用は `/requests/new` を拡張(`resubmissionOf`・承認者・元の添付の引き継ぎ)。備品は専用画面が無いため `resubmit-draft` を残す。B. 備品も新しい画面を作る。
- 決定: A。
- 理由: 備品の「借りる」は詳細画面内の小さな操作で、専用の新規画面が無い。画面を新設する範囲の拡大は避け、例外を docs に明記する。
- 未確定・要確認事項: なし

### 論点4: 汎用申請の添付の引き継ぎ
- 選択肢: A. 新規申請画面で元の添付を引き継いで表示し、提出時に `resubmission_of` を送って既存の Reactor が複製する(ユーザー選択)。B. 引き継がない。
- 決定: A。
- 理由: ユーザー選択。添付必須の申請種別でも、そのまま再申請できる。
- 未確定・要確認事項: なし(実装時の確認: 新規作成の経路(`POST /workflow-requests` + `resubmission_of`)で `CopyAttachmentsOnResubmissionDraftedReactor` が動くか。動かなければ Reactor の購読条件を直し、本 spec に追記する)

### 論点5: 同じ差戻しからの再申請の回数(A5)
- 選択肢: A. 何度でも許す(現状)。B. 元ごとに1回。
- 決定: A。
- 理由: 再申請は新しいワークフローで、元の差戻しは最終の結果のまま。画面遷移方式では提出するまで何も作られず、重複が生じるのは提出時のみ。提出は申請者本人の判断で、元ごとの制限を付けると、再申請を取り下げた後に申し直せなくなる。
- 未確定・要確認事項: なし

### 論点6: `correction-pending:recheck`(A6)
- 選択肢: A. 削除。B. 管理画面の運用コマンドに出す。
- 決定: A(ユーザー指示「不要なら削除」。不要と判断した根拠は下記)。
- 理由: 補正待ちの自動判定(TTL・検出器の版・スケジューラ・API全体のブロック)は recheck なしで動き、移行の成功時と運用コマンドの終了時に完了記録が自動で消える。recheck が担う「完了記録を手で消して全件を走査し直す」用途は、現行コードに旧形式のイベントを新たに作る経路が無いため発生しない。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
1. `utils/resubmission.ts`: `resubmissionPath` が全種類(汎用・`*_cancellation` を含む)で遷移先を返す。`null` を返すのは備品の貸出(`asset_loan` 系)のみとし、そのときだけ `resubmitDraft` を呼ぶ。
2. 汎用申請: `/requests/new?type=&resubmissionOf=&approver=&...form_schemaのkey` を受け、`WorkflowRequestNewPage` が元の申請の `form_data`・承認者・添付一覧を初期値に表示する(元の申請が `returned`・本人でなければ取り込まず通常の新規画面)。`CreateWorkflowRequestInput` に `resubmission_of` を足して提出時に送る。
3. 取消: 差戻しの取消の申請の詳細の「申請し直す」で、元の休暇の画面(日付の勤怠日画面など、`LeaveCancelDialog` を持つ画面)を開き、ダイアログを元の理由・承認者の入った状態で開く(クエリ `cancelLeave=1&reason=&approver=&resubmissionOf=`)。3種で同じ動作。
4. backend の `resubmit-draft` と `DraftWorkflowRequestHandler::assertResubmittable` は備品の貸出向けに残す。取消の `sameKind` の422は変えない(画面が到達しなくなる)。
5. `RecheckCorrectionPendingCommand` を削除し、`CorrectionPendingCompletionTest` の該当アサートを除く(`CorrectionPendingService::forget()` 自体は移行・運用コマンドが使うため残す)。`docs/27` の S5・S12・使うもの・(e) の記述から recheck を除く。`CorrectionPendingService` の docブロックも直す。
6. 結果の表示: 遷移後の画面に「差し戻された申請(◯月◯日)を元にしています」を表示する(既存の休暇画面にある表示があれば再利用)。

### テストケース
- Vitest: `resubmissionPath` が種類ごとの遷移先を返す(取消3種・汎用・備品は null)。`WorkflowRequestDetailPage` が取消の差戻しで遷移する。`WorkflowRequestNewPage` が `resubmissionOf` で初期値・添付を表示し、提出で `resubmission_of` を送る。
- PHPUnit: 汎用の `POST /workflow-requests` に `resubmission_of` を付けると元の添付が複製される、`returned` でない・他人の申請を `resubmission_of` に指定すると422(既存の検証がある場合は維持を確認)。同じ元から2回提出できる。
- 補正待ち: `CorrectionPendingCompletionTest` が recheck なしでPASS。
- E2E: `scenario-99-additional.spec.ts:74` の再申請の流れ(変えた画面を通る spec のみ)。

## 受け入れ条件
- 差し戻された申請(汎用・休暇3種・振替・月次・経費・取消3種)で「申請し直す」を押すと、元の項目が入った新規申請の画面に遷移し、提出すると新しいワークフローができる。取消の差戻しでも422にならない。
- 汎用申請の再申請で元の添付が引き継がれる。
- 備品の貸出の再申請は従来どおり動く。
- `correction-pending:recheck` がコード・テスト・docs から除かれ、関連テストがPASSする。

## 対象外
備品の貸出専用の新規画面、再申請の回数制限(論点5)、`resubmit-draft` の廃止、B7(`resubmitDraft` の500。別変更セット `20261205-candidates-cleanup-b-c`)、補正待ちの検出器の変更。

## ドキュメントへの影響
`docs/09-usecases-paid-leave.md`(取消の再申請の導線)、`docs/10-usecases-workflow.md`(再申請の方式と備品の例外)、`docs/34-usecases-asset-management.md`(備品の再申請は例外のまま)、`docs/18-ui-guidelines.md`(再申請の遷移)、`docs/27-release-runbook.md`(recheck の削除)。`candidates-20261204.md` の A4・A5・A6 に対応済みを追記。

## モック・アセット
なし

## 実装対象
`frontend/src/{utils/resubmission.ts, pages/workflow/WorkflowRequestDetailPage.tsx, pages/workflow/WorkflowRequestNewPage.tsx, api/workflowRequests.ts, components/LeaveCancelDialog, 取消を持つ画面}`とそれぞれの test・story、`backend/app/Console/Commands/RecheckCorrectionPendingCommand.php`(削除)、`backend/app/Services/EventSourcing/CorrectionPendingService.php`(docブロック)、`backend/tests/Feature/{Workflow,EventSourcing}`、必要なら `Attachment` の Reactor。

## 検証方法
`cd frontend && npx vitest run src/utils src/pages/workflow src/components/LeaveCancelDialog`、`cd backend && php artisan test --filter='Workflow|CorrectionPending|Attachment|AssetLoan'`、変えた画面を通る E2E spec のみ。

## レビュー履歴
初版(2026-12-05)

## 実装結果
未着手
