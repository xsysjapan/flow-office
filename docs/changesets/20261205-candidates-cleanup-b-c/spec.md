# 候補 B・C 群のうち、小さく安全に直せるものの是正(B6・B7・B8、C1〜C9)

ステータス: 検討中

## 変更要望(原文)
「B系、C系の対応は任せます。必要に応じて質問してください」「A7はそのまま対応をお願いします」(2026-12-05)

## 背景・目的
`candidates-20261204.md` の B・C 群のうち、挙動の穴(B6〜B8)と docs・E2E・UI の整合(C1〜C9)を直す。A7(補正待ちの検出が例外のとき APIを開ける)は現状維持と決定済みで、コードは変えず docs の記述だけ確かめる。

## 現状(As-Is)
- B6 `PaidLeaveController::validateStoreRequest`: `dates` は `array, min:1` のみ。特別休暇・代休も同じ。
- B7 `WorkflowRequestController::resubmitDraft`(:491-514): 調査では `assertResubmittable` が先に走り subject 付きは422になる。500になりうるのは元が汎用で `requestType` が無い(code null)とき `resolveRequestType` が `InvalidArgumentException` を投げる経路のみ(実行確認なし)。
- B8 `BackOfficeTaskController::bulkAssign`: `permission:backoffice_task.execute,any` だけで、どのタスクの担当も一括で変えられる。
- C1〜C9: `candidates-20261204.md` の C 群の記述のとおり(docs/16・17・09・07・11・27、E2E scenario-03・17、`support/ui.ts`、`FormField` の `error` 未指定の4画面、`AttendanceDayPage.tsx:1492,1497`、`BulkActionDialog` の `partial`、変更セット `20261128-period-leave-request/spec.md`、`tests/TestCase.php` の `actingAs()`)。

## 設計前提の検証
- 正データ/派生: B6・B8 は入口の検証と権限、C は docs・テスト・UI のみ。イベント・ReadModel は変えない(原則2への影響なし)。
- 定義と実態: C1〜C3 は docs/16・17 と実装のずれ(実装が正)。ずれの発生は返信済みの変更セット `20261128-returned-is-final`・`20261128-leave-cancellation-request` の docs 更新漏れで、docs を実装に合わせる(逆ではない)。
- イベントの意味: 変更なし。
- 原因の分類: B6〜B8 は実装の抜け。C9 は再発防止のテスト基盤。設計の誤りは無い(B1〜B5 は設計の整理で別扱い。対象外)。
- 横展開: B6 は有給・特別休暇・代休の3種に同じ上限を入れる(`ui-interaction-patterns` §2.25)。B8 は他の bulk 系のAPI(`bulk*`)に同種の穴が無いか grep で確かめ、あれば同じ是正をこの変更セットに追記してから直す。
- 廃止・統合: C7 の `BulkActionDialog` の未使用の `partial` 分岐は、使用箇所を grep(frontend・story・test)で確かめてから削除する。残す場合は理由を実装結果に書く。
- 補正・移行: なし。一覧のページング: なし。項目名の論理名: C6 で出す `FormField` のラベルは既存のまま(物理名は出さない)。

## 仕様検討

### 論点1: 対象の範囲(B・C 群のうちどれをやるか)
- 選択肢: A. 全部。B. 挙動の穴(B6〜B8)と C 群、B1〜B5 などの設計整理・性能・調査は別変更セット。
- 決定: B。
- 理由: B1(承認要否の判定の移動)・B2(`workflow_requests` の読み取り)・B3(`special_leave_types` の読み取りビュー化)・B4(`request_types` のイベント化)は、イベント・ReadModel・Command の設計変更を伴い、それぞれ独立した変更セットが要る。B5 は補正待ちの仕組み自体が D5 で削除予定。B9・B10 は必要になるまで実装しない、B11 は調査のみ。今回の A 群の変更(A1・A2・A3)と衝突させないため、B1〜B5 は A 群のリリース後に着手する。
- 未確定・要確認事項: なし

### 論点2: B6 の上限日数
- 選択肢: A. 31日。B. 93日(約3か月)。C. 366日。
- 決定: B(93日)。
- 理由: 期間の休暇(長期の特別休暇・育児・介護など)は月をまたぐ。31日では足りず、366日は実質無制限に近い。数千日の誤入力と過負荷を防ぐ目的に十分。値は定数1か所(3種で共有)に置き、レビューで変更しやすくする。
- 未確定・要確認事項: なし(レビューで値の変更の希望があれば更新する)

### 論点3: B7 の扱い
- 選択肢: A. 500になりうる経路(元が汎用で `requestType` が無い)を再現するテストを書き、再現したら422に直す。B. 再現しなければ何もしない。
- 決定: A。再現しなければテストだけ残し、コードは変えない。
- 理由: 候補の記述(順序次第で500)は調査では未再現。テストで事実を確かめてから直す。
- 未確定・要確認事項: なし

### 論点4: B8 のタスクごとの権限
- 選択肢: A. 一括でも、1件ずつの担当変更と同じ権限(対象タスクの領域)を全件で確かめ、1件でも許されなければ全体を422(全件か無かの二択)。B. 許されないタスクだけ飛ばして結果に失敗を返す。
- 決定: A。
- 理由: 原則17の「1回の呼び出し=1つの Command」と整合し、部分的な成功の扱いを避ける。1件ずつの担当変更の権限判定(`backoffice_task.execute` のスコープ)が既にあるなら再利用する。
- 未確定・要確認事項: なし

### 論点5: C8 の `intermediate-conflict-resolution.diff`(533行)
- 選択肢: A. 残す。B. 削除。
- 決定: A(残す)。
- 理由: 変更セットは履歴として残す運用で、競合解消の記録は後で原因を辿る資料になる。削除の利益(533行の削減)は小さい。
- 未確定・要確認事項: なし

### 論点6: C5 の E2E
- 決定: `randomNextMonthWorkingDate` の `toISOString().slice(0,10)` はローカル日付の整形に直す。`scenario-17` のテスト1(種別の作成・無効化・有効化)は Vitest に移して E2E から外す(原則16)。付与日は固定の「今月1日」をやめ、実行日に依存しない日付にする。`getByRole('status', { name })` は `exact: true`。`support/ui.ts` の `pickDate` は今日のセルを選べるように直す。
- 理由: 原則16(E2E は主要導線のみ)と、日付依存の不安定さの除去。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
1. B6: 休暇3種の期間申請の `dates` に `max:93`(定数1か所を共有)。日本語のエラーメッセージ。上限ちょうど・超過のテスト。
2. B7: `resubmitDraft` で元が汎用かつ `requestType` 無しの経路のテスト。500なら422に直す。
3. B8: `bulkAssign` で各タスクの担当変更の権限を確かめ、許されないものがあれば全体を422。他の bulk 系も grep で確かめる。権限のあるタスク・無いタスクが混ざるテスト。
4. C1: `docs/16` に `cancellation_workflow_request_id`・`cancellation_status`(休暇3種の申請の表)、`attendance_day_leaves.cancellation_status`、`leave_request_workflow_links.purpose` を追記。
5. C2: `docs/17` の `*_resubmitted`(旧イベント。現行コードは生成しない)の説明を「過去のイベントとして読めるだけで新規には記録しない」に、`paid_leave_request.cancelled` の説明から「差戻しからの取消」を除く。
6. C3: `docs/09:264,343,385,395`・`docs/07:683,338`・`docs/11:140`・`docs/16:1000-1001` の「再提出」を、休暇は「再申請(新しい申請)」、月次は「提出」に揃える。
7. C4: `docs/27` 3.12〜3.14 に「frontend を同じリリースで配置する(先に backend だけを上げない)」を足し、3.15 の配備でも frontend を同時に配置すると書く。
8. C5・C6・C7: 上の論点6のとおり。C6 は `PaidLeavePolicyPage.tsx:750-787`・`SpecialLeaveAdminPage` の手動付与・`WorkflowRequestListPage.tsx:457`・`LeaveCancelDialog.tsx:99-104` で、バックエンドの項目キー付き422を `FormField` の `error` に出す。C7: `AttendanceDayPage.tsx:1492,1497` の `role=menu` 内の項目でない `<p>` を `role=none` 相当の見出し要素(`role=group` の `aria-label` 等)に移し、`BulkActionDialog` の `partial` 分岐を削除する。
9. C8: `20261128-period-leave-request/spec.md` の「(設計レビューの後に確定する)」と未解決の記述を実装の確定内容に更新する(履歴は「レビュー履歴」に追記し、消さない)。
10. C9: `tests/Feature/EventSourcing/Concerns/BuildsReadModelRebuildFixtures.php` に `actingAsEventUser()`(`Sanctum::actingAs($admin, ['*'])` を包む)を足し、HTTP を使う作り直し系のテストで使う。
11. A7: コードは変えない。`docs/27` と `CorrectionPendingService` の記述が「検出が例外のとき APIを開ける(安全側に止めない)」と一致しているか確認し、無ければ1行足す。

## 受け入れ条件
- 期間申請に94日以上の `dates` を送ると休暇3種とも422になり、93日は通る。
- `bulkAssign` が権限のないタスクを含むと422で、1件も変わらない。
- B7 は「500にならないこと」を確かめるテストがPASSする。
- C1〜C4・C8 の docs・変更セットが実装と一致している(該当行を grep で確認)。
- C5・C6・C7・C9 の変更した frontend の Vitest、変えた画面を通る E2E spec、関連するバックエンドのテストが全てPASSする。

## 対象外
B1〜B5(設計整理。リリース後に別変更セット)、B9〜B11、D 群、A7 のコード変更、C8 の diff の削除。

## ドキュメントへの影響
`docs/16`・`docs/17`・`docs/09`・`docs/07`・`docs/11`・`docs/27`、`docs/changesets/20261128-period-leave-request/spec.md`、`docs/18-ui-guidelines.md`(C6・C7 の方針に変更があるときのみ)、`candidates-20261204.md`(対応済み・見送りの記録)。

## モック・アセット
なし

## 実装対象
`backend/app/Http/Controllers/Api/{PaidLeaveController,SpecialLeaveController,CompensatoryLeaveController,BackOfficeTaskController,WorkflowRequestController}.php`、`backend/tests`、`frontend/src` の C6・C7 の各ページ・`BulkActionDialog`、`frontend/e2e`(scenario-03・17・support/ui.ts)、上記 docs。

## 検証方法
`cd backend && php artisan test --filter='PaidLeave|SpecialLeave|Compensatory|BackOfficeTask|Workflow|ReadModelRebuild'`、`cd frontend && npx vitest run`、変えた画面を通る E2E spec のみ。

## レビュー履歴
初版(2026-12-05)

## 実装結果
未着手
