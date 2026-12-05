# 未対応の課題・変更候補(2026-12-04)

PR(ブランチ `claude/great-turing-6ul4k2`)の全体レビュー(2026-11-29)と、その後の作業で見つかった未対応の項目。いずれも**今回のリリースには含めない**(リリース移行の手順は docs/27 3.15)。着手するときは変更セット(`.claude/skills/changeset`)を作る。UI の課題は `docs/18-ui-guidelines.md` の「今後の課題」、原則15の残りは `docs/03-architecture.md` 3.10 にも記録がある。

## A. 仕様の判断が要るもの(PR レビューの中)

| # | 内容 | 根拠 | 判断・方針案 |
|---|---|---|---|
| A1 | **特別休暇・代休が申請中の月でも、月次勤怠を提出できる**。提出後は、その休暇の承認(Recalculate)も差戻し・取下げ(Release)も、締めの判定で422になり、月次が差し戻されるまで動かせない。期間の申請は月をまたげるので起きやすい | `PaidLeaveApprovalGuard.php:27-37` は有給の申請中(と取消の申請中)しか見ない。`RecalculateAttendanceDayForLeaveHandler.php:38`・`ReleaseLeaveFromAttendanceDayHandler.php:47` は管理者の例外なしで締めを通る | ガードを3種の休暇の申請中に広げ、「申請中の休暇がある月は提出できない」シナリオテストを足す |
| A2 | **自己承認が承認者の権限を確かめない**(以前からの動き)。申請者が自分を承認者にすると、提出と同時に承認される。「承認が必要」の設定(休暇・休暇の取消・月次勤怠)が、権限の無い利用者でも自己承認で通せる | `SubmitWorkflowRequestHandler.php:60-73`。仕様(leave-cancellation-request 論点2)どおり | 自己承認は承認者が `approval.execute` を持つときだけにする、または休暇・月次は自己承認を拒否する |
| A3 | **振替休日の承認が勤怠の集約を直接書き換える**(原則15の違反)。承認時の締め判定が無く、月次提出のガードも振替休日の申請中を見ない。申請→月次提出→承認の順で、締めた月の勤務予定が入れ替わる(要確認) | `ShiftSwapRequestApprover.php:46-98`(`EmployeeCalendarEntryAggregate`・`employee_calendar_entries` を直接読み書き)、`RequestShiftSwapHandler.php:174`(締め判定は申請時だけ) | 承認のイベントを勤怠の文脈の Reactor が受けて勤務予定を入れ替える。最低限、承認時にも締めを判定する |
| A4 | **差し戻された取消の申請に「申請し直す」が出る**。押すと必ず422(元の申請と同じ種類でないため)。docs/09:375 は、取消の申請のやり直しは休暇の画面の「取消を申請する」から | `WorkflowRequestDetailPage.tsx:248-270`、`utils/resubmission.ts:20-52`(`*_cancellation` は `null`) | `*_cancellation` のときは「申請し直す」を出さず、休暇の画面の取消の操作へ案内する。テストを足す |
| A5 | 同じ差し戻された申請から何度でも「申請し直す」ができる(元が既に申請し直されたかを確かめない) | `DraftWorkflowRequestHandler.php:77-101` | 許すなら現状でよい。重複を防ぐなら元ごとに1回 |
| A6 | `correction-pending:recheck` は CLI のみ(管理画面から実行できない)。data-correction の「運用コマンドは管理画面から」と別扱い | `RecheckCorrectionPendingCommand.php` | 削除済み(20261205-resubmission-via-new-request-screen) |
| A7 | 補正待ちの検出が例外になると「補正待ちでない」(APIを開ける)。安全側(止める)にするかは未決 | `CorrectionPendingService`(全APIを503にしないための現状維持) | 運用で判断 |

## B. 設計・コードの整理(原則・性能)

| # | 内容 | 根拠 |
|---|---|---|
| B1 | 承認の要否の判定が Controller に残っている(月次勤怠・経費)。原則9・17 | `AttendanceController::submitMonth`(`attendance_requires_approval`・`PaidLeaveApprovalGuard`)、`ExpenseClaimController.php:327` |
| B2 | **完了**(変更セット `20261205-approval-api-unification`。Resource の `workflow_request_id` を対応表から引き、ドメイン別の承認・差戻し・`to-approve` を廃止して共通の承認APIに統一。Controller・Console の `workflow_requests` の読み取りはアーキテクチャテストで検査。`RepairCancelledAttendanceMonthsCommand` は `20261205-release-migration-removal` で扱う)。以前の内容: Controller・Console が `workflow_requests` を読む(「提出済み」の判定など。状態が要るので対応表だけでは足りない) | `ExpenseClaimController::submittedWorkflowRequestId`・`ShiftSwapRequestController`・`AttendanceController::submittedWorkflowRequestFor`・`BackOfficeTaskController` の `loadMorph`・`RepairCancelledAttendanceMonthsCommand`(docs/03 3.10 に記録済み) |
| B3 | **完了**(変更セット `20261205-attendance-special-leave-type-view`。勤怠・Export は勤怠の読み取りビュー `attendance_special_leave_types` を読む。アーキテクチャテストで検査)。以前の内容: 勤怠・Export が `special_leave_types` を直接読んでいた | `AttendanceController.php`(残数警告)・`MonthlyOvertimeCalculator.php`・`AttendanceExcelBuilder.php`(docs/03 3.10 に是正済みと記録) |
| B4 | **完了(backend。変更セット `20261205-request-type-events`)**: 申請種別を `request_type.created/updated` のイベントにし、IDを `uuid5(code)` にした(`RequestTypeProjector` だけが書く。移行は運用コマンド `events:migrate-request-types`。本番の実行はユーザーの許可の後。docs/27 3.17)。以前の内容: 申請種別マスタ(`request_types`)自体がイベント化されていない(管理画面から直接書く) | `RequestTypeController` |
| B5 | 補正待ちの検出器は全イベントを PHP で読む(完了の永続化で移行後は走査しない。移行前は毎分) | `CorrectionPendingService`、`LegacyWorkflowDraftedDetector`・`LegacySpecialLeaveTypeDetector`。SQL の JSON 関数・`EXISTS` で絞る |
| B6 | 期間申請の日数に上限が無い(数千日を1回で申請できる) | `PaidLeaveController::validateStoreRequest`(`dates` は `array, min:1` だけ。特別休暇・代休も同じ) |
| B7 | `resubmitDraft` が subject を持つワークフローを渡されると、順序次第で500になる(今は先に422) | `WorkflowRequestController` の `resubmitDraft` |
| B8 | `BackOfficeTaskController::bulkAssign` が、どのタスクの担当も一括で変えられる(以前から) | `permission:backoffice_task.execute,any` |
| B9 | リリース移行を2段に分ける予備案(コード未実装)。本番の複製でも1トランザクションが通ったので、必要になれば実装する | docs/27 3.15 (b)3 |
| B10 | 移行の同じ秒の参照・id順と発生時刻の順のずれ、主キーの無い ReadModel の分割読み | レビュー(低)。実害は小さい |
| B11 | 孤児行を作った過去の処理の特定(現行コードに経路は無い。2026-11-24 の `5a7d2154` より前は cascade 頼り)。**2026-12-05 対応(変更セット `20261205-ci-mysql57-and-orphan-investigation`)**: 読み取り専用の調査 SQL(`assets/orphan-investigation.sql`)を用意し、削除経路の PHPUnit(`AttendanceDayDeletionCascadeTest`。FK 有効・無効)を追加した。**調査 SQL の結果(2026-12-05、ユーザー報告): 3つの結果とも 0 件(行ごとの分類 0 件→区分ごとの件数 0 件→親イベントの有無 0,0)**。調査時点では孤児行は無く、削除経路由来の欠陥は見つからなかった(修正の変更セットは不要)。**実行したのは本番環境(2026-12-05、報告の直前)**。本番に孤児行は無い(リハーサルのダンプで見つかった27件は本番には存在しなかった)。CI の MySQL 5.7 ジョブの結果待ちのため変更セットは実装中 | 変更セット `20261204-release-migration-rehearsal-fixes` |

## C. frontend・E2E・docs の整合(レビューの中・低)

- C1: `docs/16` に休暇3種の申請の表の `cancellation_workflow_request_id`・`cancellation_status`、`attendance_day_leaves.cancellation_status`、`leave_request_workflow_links.purpose` の列が無い(M2)。
- C2: `docs/17` の `*_resubmitted`(有給・特別休暇・代休)が「差戻しからの再提出」と今も使うように書かれている(現行コードは生成しない旧イベント)。`paid_leave_request.cancelled` の「差戻しからの取消」も、差戻しを最終にした変更に反する(M3)。
- C3: `docs/09:264,343,385,395`・`docs/07:683,338`・`docs/11:140`・`docs/16:1000-1001` に「再提出」の古い記述が残る(休暇は「再申請(新しい申請)」に、月次は「提出」に揃える)(M4)。
- C4: `docs/27` 3.12〜3.14 に「frontend を同じリリースで配置する(先に backend だけを上げない)」を足す。種別ID・付与ルールIDの UUID 化と一括 API の応答の形の変更は、旧い frontend と組み合わせると壊れる(M5)。リリース手順 3.15 の配備では frontend も同時に配置すること。
- C5: E2E: `scenario-17` と `scenario-03` の `randomNextMonthWorkingDate` が `toISOString().slice(0,10)` を使い、JST の環境では日付が1日前になる(M6)。`scenario-17` のテスト1(種別の作成・無効化・有効化)は Vitest で確かめられるので、E2E から外す(M7)。付与日を「今月1日」にしているため毎月1日に実行すると失敗する(L1)。`getByRole('status', { name: '承認済み' })` が部分一致(L2)。`support/ui.ts` の `pickDate` が今日のセルを選べない。
- C6: `FormField` に `error` を渡していない画面(`PaidLeavePolicyPage.tsx:750-787`・`SpecialLeaveAdminPage` の手動付与・`WorkflowRequestListPage.tsx:457`・`LeaveCancelDialog.tsx:99-104`)。`field-errors-near-fields` の方針から外れる(L3)。
- C7: `AttendanceDayPage.tsx:1492,1497` が `role=menu` の中に項目でない `<p>` を置いている(L4)。`BulkActionDialog` の `partial` の分岐は使われていない(L6)。
- C8: 変更セット `20261128-period-leave-request/spec.md` の「(設計レビューの後に確定する)」と未解決の記述が古い(L7)。`docs/changesets/20261123-rebuild-drift-fixes/` と `20261124-user-projection-settings-at-replay/` の `intermediate-conflict-resolution.diff`(533行)を残すか確認(L8)。
- C9: `tests/TestCase.php` の `actingAs()` 互換処理は、イベントを経ずに `role_assignments` 等を書く。作り直し系のテストで HTTP を使うときは `Sanctum::actingAs($admin, ['*'])` を使う(再発防止のヘルパー `actingAsEventUser()` を `tests/Feature/EventSourcing/Concerns/BuildsReadModelRebuildFixtures.php` に足す)。

## D. 継続的な作業・以前の候補

- D1: 業務シナリオを PHPUnit の業務シナリオテストへ段階的に移す(原則16)。
- D2: UI の課題(`docs/changesets/candidates-20261124.md` の #10 Dialog の大きな作業をページへ・#11 複数機能の画面の分割・#12 一覧の中の作成フォーム。docs/18 の課題のまま)。**規模が大きいため後日。現状調査の結果は `candidates-d2-ui-investigation-20261205.md` に保存済み**(2026-12-05 ユーザー判断)。
- D3: MySQL 8 の環境で動かす場合の再確認(本番は 5.7.27。リハーサルは 5.7.44 で成功)。**2026-12-05 対応(変更セット `20261205-ci-mysql57-and-orphan-investigation`): CI に `migrate-mysql57` ジョブ(`mysql:5.7`)を追加した(実装済み。CI の実行結果は未確認。このクローンには mysqld が無いため手元では確認できない)。MySQL 8.0 のテスト実行は対象外。** **初回の CI(PR #135)で15件(エラー13・失敗2)が出た。本番でも起きうる不具合1件(`AssetProjector` の `returned_at`)は修正し、SQLite 前提のテスト(`sqlite-only` グループ)は `phpunit.mysql.xml` で外した(変更セット `20261205-mysql57-ci-findings`、`docs/27` に一覧と理由。修正後の CI の結果は未確認)。**
- D4: テストの高速化の残り(C)。作り直し(`ReadModelRebuilder`)・移行のテストは1件 1.5〜12 秒。並列実行で GitHub の Backend Tests は約 275 秒に収まったので行っていない。`ReadModelFingerprinter` の表の定義の調査(外部キー・主キー・列の型)をプロセス内でキャッシュする、テストで比べる表を絞る、などはプロファイルしてから(変更セット `20261204-test-speed-and-migration-cleanup`)。
- D5: 本番のリリース移行が済んだ後、リリース移行の実装(`ReleaseMigrator`・各 Migrator・検出器・`RebuildBlockers`・複合シナリオのテスト・補正待ちの仕組みのうち一回限りのもの)を削除する(docs/27 に実行の記録を残す)。

## E. 2026-12-05 の変更セットで見送った候補

- E1: **承認種類ごとに「誰が承認できるか」を設定できる仕組み**(ワークフロー作成)。現状は承認ルートの `approval.execute`(global・approval_task)で一律。`20261205-self-approval-requires-permission` は、承認者の判定を `EffectiveAccessResolver` の1か所に集め、将来この仕組みへ差し替えやすくしてある。
- E2: **バックオフィスのタスクの領域(部署と権限の対応)の定義**。単件・一括の担当変更と、`changeStatus` が、タスクの領域を見ずに誰でも任意のタスクを触れる。`20261205-candidates-cleanup-b-c` は担当者の検証のみ行う。
- E3: **産休などのユーザー単位の非在籍区間**(休職・産休中の勤怠・有給付与・代休の期限・承認者の候補への影響を含む)。要件・論点の整理から始める。
- E4: 取消の申請の差戻しからの「申請し直す」で、前回の取消の理由を引き継ぐ(現状は元の休暇の理由)。取消の subject に取消の理由を足す。【完了: `20261205-leave-resubmission-reason-and-lookup`】
- E5: 休暇3種の申請の個別取得 API(`useLeaveRequestLookup` が自分の申請一覧を先頭から探している)。【完了: `20261205-leave-resubmission-reason-and-lookup`】
- E6: `system_settings` の業務設定(承認の要否・閾値・締め日など)を各ドメインのイベント(`ApprovalRequirementChanged` など)へ移す。項目ごとに業務/非業務を分類してから(CQRS・ES 適用規約。`20261205-architecture-convention`)。E1(承認種類ごとの承認者設定)は規約4(承認条件はドメインのルールとして明示的にモデル化)と関連する。
- E7: 既存のマスター・設定の棚卸し(経費種別・備品種別・グループ種別・勤務形態・会社カレンダー・承認ルート・ロールなどが、規約の適用例の表どおりイベント化されているかを確認し、違反を候補に起票する)。
- E8: `ShiftSwapRequestController::show`(:169-171)が所有者チェックをしておらず、認証済みなら誰でも他人の振替休日の申請を取得できる(既存の問題)。本人・承認者・権限者以外は404にする。

## 2026-12-05 対応状況

2026-12-05 に変更セットで対応済み: A1・A3(`20261205-month-submit-guard-and-shiftswap-reactor`)、A2(`20261205-self-approval-requires-permission`)、A4・A5・A6(`20261205-resubmission-via-new-request-screen`)、A7(コードは現状維持、docs/27 に記述を追加)、B6・B7・B8・C1〜C9(`20261205-candidates-cleanup-b-c`。B8 は担当者の検証のみ)。E4・E5(`20261205-leave-resubmission-reason-and-lookup`。C5 は別の変更セット)。B2(`20261205-approval-api-unification`)。B1(`20261205-approval-requirement-in-handlers`)。保留: 代休の有効期限(`20261205-compensatory-leave-validity-from-work-date`)。未対応のまま: B4・B5・B9〜B11・D 群。

### 2026-12-05 追記: リリース移行の削除(`20261205-release-migration-removal`)
- D5: 完了。リリース移行の一回限りの実装(Migrator・Planner・検出器・`RebuildBlockers`・`CorrectionPendingService`・補正待ちの frontend・`MigrateReleaseCommand` ほか)を削除した。削除の直前のコミットは `7a1fbea`(docs/27 3.15 から参照)。
- B5: 不要(D5 により検出器・補正待ちの実装自体が無くなった)。
- B9: 不要(D5 により移行の実装自体が無くなった)。
- B10: 不要(D5 により移行の実装自体が無くなった)。
- D4: 完了。`ReadModelRebuilder` の表ごとの `new ReadModelFingerprinter` を、前後それぞれ1インスタンスにまとめ、スキーマ調査(`getColumns`・`getForeignKeys`・`getIndexes`)だけをインスタンス内で使い回すようにした(内容のキャッシュは前後で共有しない)。
