# 月次勤怠の提出ガードを全休暇・振替休日へ広げ、振替休日の承認を勤怠の Reactor にする(候補 A1・A3)

ステータス: 完了

## 変更要望(原文)
「A1、A3、A7はそのまま対応をお願いします。」(候補 A3 の範囲は「Reactor化まで」、振替休日の申請中を月次提出のブロック対象にするかは「ブロックする」とユーザーが回答。2026-12-05)

## 背景・目的
特別休暇・代休・振替休日が申請中の月でも月次勤怠を提出でき、提出後はその承認・差戻しが締め判定で422になり動かせなくなる(A1)。振替休日の承認は勤怠の集約を直接書き換え(原則15違反)、承認時の締め判定が無い(A3)。A1 を直すと通常の経路で「申請→月次提出→承認」は起きなくなるため、A3 の Reactor 化は、原則15の是正と、締め判定の防御(ロック・リリース前から残る申請中の振替休日)のための変更である。

## 現状(As-Is)
- `backend/app/Domain/Attendance/Services/PaidLeaveApprovalGuard.php`: 申請中は有給のみ(`AttendanceDayLeaves::hasSubmittedOfKindIn(..., KIND_PAID, ...)`)。取消申請中は3種とも見ている。判定元は勤怠文脈の ReadModel `attendance_day_leaves`(3種とも `AttendanceDayLeaveProjector` が作る)。
- 呼び出し元(2箇所): `AttendanceController::submitMonth`(:808・:828。B1)と `SubmitAttendanceMonthHandler`(:31・:51)。
- 振替休日: `ShiftSwap/Services/ShiftSwapRequestApprover.php` が `employee_calendar_entries`(`App\Models\EmployeeCalendarEntry`)を読み、`EmployeeCalendarEntryAggregate` を直接 `assign`(L59, L77)。振替先日の勤務予定が未展開なら `resolveOrCreateSubstituteAssignment`(L116-170)が `WorkStyleFallbackResolver` で働き方を解決して先に作る(解決できなければ「働き方を特定できないため承認できません」の422)。承認時の締め判定は無い。申請時の判定のみ(`RequestShiftSwapHandler::assertSwappable` L126-127,170。実績あり日の判定も同所)。承認は `ShiftSwapApprovalOnWorkflowRequestApprovedReactor` → `ApproveShiftSwapRequestHandler`、承認不要の直接申請は `RequestShiftSwapHandler:136,150`。
- `ShiftSwapRequestApproved` イベントは `approvedByUserId` しか持たない。`EmployeeCalendarEntryAssigned` に申請IDは無い(`SpecialLeaveAttendanceRateProjector`・`AbstractLeaveAttendanceRateProjector` が購読)。
- 振替休日の申請は、下書き作成と同じ同期の連鎖で提出まで進む(`ShiftSwapRequestOnWorkflowRequestDraftedReactor` → `SubmitWorkflowRequestOnShiftSwapRequestSharedReactor`)。ワークフロー未提出で残る「下書き」は作れない(`ShiftSwapRequestTest` L444- が作成直後の `submitted` を確認)。
- `RequestShiftSwapHandler` に、同じ日付の申請中の重複を拒む判定が無い。
- 休暇の承認の先例: `RecalculateAttendanceDayForLeaveHandler:38` が `AttendanceEditGuard::assertMutable`、失敗は `DomainRuleException`(422)で連鎖全体を取り消す。
- 新しい ReadModel 表は `ReleaseReadModelChanges::emptyBeforeTables()` に載せる必要がある(`ReleaseReadModelChangesTest` L30-47 が migration の create(`CREATED_SINCE=2026_11_28` 以降)と一覧の一致を検査)。Command→Handler の登録は `config/domain.php`(L779付近)。Projector・Reactor は `config/event-sourcing.php` の個別登録が要るかを実装時に確認する(既存の `AttendanceDayLeaveProjector` が登録されていないため、自動検出の見込み)。
- 既存テスト: `tests/Feature/Attendance/AttendanceLeaveScenarioTest.php`(有給の申請中ブロック。メッセージ完全一致 L515)、`tests/Feature/ShiftSwap/ShiftSwapRequestTest.php`。

## 設計前提の検証
- 正データ/派生: 勤務予定の正は `employee_calendar_entries`(`EmployeeCalendarEntryAggregate`)。振替休日の申請の状態は ShiftSwap 文脈の `shift_swap_requests`(ReadModel)。月次提出ガード・承認の Reactor がそれを直接読むと原則15違反なので、勤怠文脈が自分の読み取りビュー `attendance_shift_swap_requests` を持ち、ガードも Reactor もそれだけを読む(`attendance_day_leaves` と同じ流儀)。
- 定義と実態: 「ワークフロー未提出の下書き」はこの種別に存在しない。ユーザー決定「ブロックする」は「申請中(Requested 以降、承認・差戻し・取消まで)をブロック」で満たされる。
- イベントの意味: `ShiftSwapRequestApproved` は承認の事実だけを持ち、勤務予定を入れ替えるのに必要な情報(社員・対象日・振替先日)を持たない。そのため Reactor の入力は新ビュー(Approved の後も日付を保持)から引く(論点5)。入れ替えの冪等性のため `EmployeeCalendarEntryAssigned` に任意項目 `shiftSwapRequestId` を足す(後方互換。旧イベントは null)(論点6)。
- 原因の分類: A1 は実装のミス(種別の絞りすぎ)。A3 は設計の誤り(原則15違反)なので、対症療法(承認時に締め判定だけ足す)ではなく Reactor 化を選ぶ(ユーザー決定)。
- 横展開: 休暇3種は A1 で揃える。承認で勤怠を直接書く経路は ShiftSwap のみ(調査済み)。UI の変更はなく、`ui-interaction-patterns` §2.25 の操作感は対象外(422メッセージのみ)。
- 廃止・統合: なし。補正・移行: 既存データの補正はしない。新ビューはリリース移行の再生(`event-sourcing:replay`・docs/27)で既存の申請中の振替休日から作られる(`emptyBeforeTables` に載せる)。
- 一覧のページング: 一覧の新設なし。画面の項目名: 画面追加なし。

## 仕様検討

### 論点1: A1 のガードの範囲
- 選択肢: A. 有給・特別休暇・代休の3種の申請中をブロック。B. 有給のみ(現状)。
- 決定: A。
- 理由: 提出後に承認も差戻しも動かせなくなる詰みを防ぐ。取消申請中は既に3種を見ている。
- 未確定・要確認事項: なし

### 論点2: A3 の承認の実行場所
- 選択肢: A. 承認時に ShiftSwap 側へ `AttendanceEditGuard` を足すだけ。B. `ShiftSwapRequestApproved` を勤怠文脈の Reactor が受け、勤怠の Command で勤務予定を入れ替える。
- 決定: B(ユーザー決定)。
- 理由: 原則15。勤怠の集約は勤怠文脈だけが書き、締め判定も勤怠側で行う。
- 未確定・要確認事項: なし

### 論点3: 承認時に締め済みの月だった場合と、その後の出口
- 選択肢: A. 422で承認の連鎖全体を取り消す(休暇の先例)。B. 承認だけ通し入れ替えをしない。
- 決定: A。承認待ちの申請が残ったまま月が締まった場合(リリース前から残る申請中、締めの運用)、承認者は承認できないが、申請者は取消(`CancelShiftSwapRequest` 相当。勤務予定は未変更なので締め判定は不要)で解消できる。この経路をテストで確かめる。
- 理由: B は「承認済みなのに予定が変わらない」不整合を作る。
- 未確定・要確認事項: なし

### 論点4: ユーザー決定「ブロックする」の意味
- 決定: 申請中(`ShiftSwapRequested` から `Approved/Returned/Cancelled` まで)の振替休日が対象月(target_date または substitute_date)にある社員の月次提出を拒否する。「下書き」の語は仕様・テストから除く。
- 理由: 実際には提出されない下書きは存在しない(現状欄)。
- 未確定・要確認事項: なし

### 論点5: Reactor の入力(日付の取得元)
- 選択肢: A. `ShiftSwapRequestApproved` に社員・対象日・振替先日を足す。B. 新ビューを Reactor の入力にする(ShiftSwap の `shift_swap_requests` は読まない)。
- 決定: B。ビューは Approved 後も日付を保持する(status で区別)。
- 理由: 既存イベントの意味を変えず、`datesOfRequest` と同じ流儀(`AttendanceDayOnSpecialLeaveRequestReactor`)。A は ShiftSwap 側のイベントに勤怠の都合の項目を足す形になる。
- 未確定・要確認事項: なし

### 論点6: 入れ替えの冪等性
- 選択肢: A. `EmployeeCalendarEntryAssigned` に任意項目 `shiftSwapRequestId` を足し、entry 集約が適用済みの申請IDを保持して二重適用を拒む。B. 専用イベントを新設(`EmployeeCalendarEntryAssigned` の購読者が拾えなくなる)。C. ReadModel に適用済みを持つ(ReadModel を判定の正にするため不可)。
- 決定: A。入れ替えは状態の反転なので、同じ申請IDの再適用は何もしない(エラーにもしない)。
- 理由: 既存の購読者(`*AttendanceRateProjector`)を壊さず、再生でも同じ結果になる。再実行が起きうるのは二重の dispatch・リトライ(Spatie は通常 Reactor を replay しない)。
- 未確定・要確認事項: なし

### 論点7: 承認時の再検証の範囲
- 決定: 勤怠側 Handler は、両日に `AttendanceEditGuard::assertMutable`、両日に実績(`actual_start_at`)が無いこと、申請時と同じ入れ替え可能性の条件(`assertSwappable` と同じ判定。共有できる判定クラスへ移す)を確かめる。申請時には、同じ社員・同じ日付に pending の振替休日がある申請を拒む(二重申請で二重に入れ替わるのを防ぐ。ビューで判定)。
- 理由: 承認までの間に実績・ロック・別申請で状態が変わりうる。
- 未確定・要確認事項: なし

### 論点8: 振替先日の勤務予定が未展開のとき
- 決定: `resolveOrCreateSubstituteAssignment` の処理(働き方の解決・作成・解決不能時の422)を勤怠側 Handler へ移し、作成と入れ替えを1つの `persistInTransaction` で行う。
- 理由: 勤怠の集約の作成も勤怠文脈の責務。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
1. `PaidLeaveApprovalGuard`(`LeaveApprovalGuard` へ改名。呼び出し元は `AttendanceController::submitMonth`・`SubmitAttendanceMonthHandler` の2箇所を追随)は、有給・特別休暇・代休のいずれかの申請中(`attendance_day_leaves.request_status = submitted`)または振替休日の申請中(ビュー)がその月にあれば `DomainRuleException`。メッセージは種類に依らない日本語に直し、`AttendanceLeaveScenarioTest` の完全一致アサートを更新。取消申請中の判定は従来どおり。
2. 勤怠文脈に ReadModel `attendance_shift_swap_requests`(一意キー: `request_id`。`employee_id`・`target_date`・`substitute_date`・`status`[pending/approved/returned/cancelled])と Projector を新設。`ShiftSwapRequested` で作成、`Approved/Returned/Cancelled` で status を更新(`AttendanceDayLeaveProjector` の `updateOrCreate`/`update` の使い分けに揃える)。migration、`docs/16`、`ReleaseReadModelChanges::emptyBeforeTables()` への追加。
3. ガード用の問い合わせは `Attendance/Support/` に置く。pending で target_date または substitute_date が対象月に入るものを対象とする(月をまたぐ振替では両月で拒否)。
4. `ShiftSwapRequestApprover::approve` から `EmployeeCalendarEntry*` の参照と勤務予定の書き込みを全て除く。`ApproveShiftSwapRequestHandler`・`RequestShiftSwapHandler:150`(承認不要の直接申請)は `ShiftSwapRequestApproved` の記録だけを行い、1トランザクションの連鎖で勤怠の Reactor が入れ替える。
5. 勤怠文脈に Reactor(`...OnShiftSwapRequestApprovedReactor`)と Command(例 `SwapEmployeeSchedule`、`config/domain.php` に登録)。Reactor はビューから社員・対象日・振替先日を引き、Handler が論点7・8の処理と入れ替えを行い、各 `EmployeeCalendarEntryAssigned` に `shiftSwapRequestId` を付ける。`EmployeeCalendarEntryAggregate` は適用済みの申請IDを保持する。
6. `RequestShiftSwapHandler` は、同じ社員・同じ日付に pending の振替休日があれば申請を拒む(`DomainRuleException`)。
7. アーキテクチャテスト(`WorkflowTablesNotReadByOtherContextsTest` と同方式)で、`ShiftSwap` ドメインが `EmployeeCalendarEntry`・`EmployeeCalendarEntryAggregate` を参照しないことを検査する。
8. `docs/03-architecture.md` 3.10 に、ShiftSwap の承認が勤怠の集約を直接書いていた違反を是正した旨を記録する(元の記述が無いことを確認のうえ、既存の例外の一覧の書き方に合わせる)。

### テストケース(`domain-test`)
- ガード単体: 有給/特別休暇/代休/振替休日(target・substitute のどちらでも、月をまたぐ振替は両月)の申請中で拒否、承認後・差戻し後・取消後・他月は許可、取消申請中は従来どおり拒否。
- シナリオ(PHPUnit): 特別休暇の申請→月次提出が422→差戻し→提出成功。代休も同様。振替休日の申請→月次提出が422→取消→提出成功。申請後に承認してから提出が成功。
- シナリオ: 振替休日の申請後に、実在する経路(`AttendanceLock` の作成と管理者による月の締め)で月を締め、承認が422で勤務予定・`shift_swap_requests`・ビューが承認前のまま。片方の月だけが締め済みでも422。申請者の取消で解消できる。
- シナリオ: 通常の承認で両日が入れ替わる(振替先日が未展開でも。働き方が解決できなければ422で何も残らない)/承認不要の直接申請でも入れ替わり、勤怠側が失敗すると申請ごと取り消される/同じ申請IDの再適用で二重に入れ替わらない/実績ありの日・同じ日付への二重申請は拒否。
- リビルド: Projector のリビルドと `emptyBeforeTables` の空→再生(既存の pending が復元され、月次提出ガードが効く)。`ReleaseReadModelChangesTest` がPASS。

## 受け入れ条件
- 特別休暇・代休・振替休日が申請中の月は月次提出が422になり、差戻し・取消で解消すると提出できる。取消申請中は従来どおり拒否される。
- 締め済みの月に対する振替休日の承認は422で、勤務予定は変わらず、申請者は取消で解消できる。
- 振替休日の承認で勤怠集約を書くのは勤怠文脈の Reactor/Handler のみで、アーキテクチャテストがPASSする。
- 上記のテストと、既存の ShiftSwap・Attendance・ReadModel リビルド・リリース移行系テストが全てPASSする。

## 対象外
B1(Controller の承認要否判定。ガード呼び出しの二重化はそのまま)、B2・B3、振替休日の UI 変更、承認イベントの取り消し(原則13)。

## ドキュメントへの影響
`docs/16-database-schema.md`(新ビュー)、`docs/17-events.md`(`EmployeeCalendarEntryAssigned` の `shiftSwapRequestId`・購読関係)、`docs/03-architecture.md` 3.10、`docs/08-usecases-calendar-shift.md`(振替休日の承認・締め・二重申請)、`docs/07-usecases-attendance.md`(月次提出の条件)、`docs/27-release-runbook.md`(新ビューの再生。既存の手順で足りるかを確認し、足りなければ追記)。`candidates-20261204.md` の A1・A3 に対応済みを追記。

## モック・アセット
なし

## 実装対象
`backend/app/Domain/Attendance/{Services,Support,Projectors,Reactors,Commands,Handlers,Events,Aggregates}`、`backend/app/Domain/ShiftSwap/{Services,Handlers}`、`backend/config/domain.php`(必要なら `event-sourcing.php`)、`backend/app/.../ReleaseReadModelChanges.php`、`backend/database/migrations`、`backend/app/Models`、`backend/tests/{Feature,Unit}`。

## 検証方法
`cd backend && php artisan test --filter='Attendance|ShiftSwap|ReadModelRebuild|ReleaseReadModelChanges|Architecture'`(最後にバックエンド全体)。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: ①イベント payload 不足 → 論点5(ビューを入力にする)。②冪等性の置き場が無い → 論点6(`shiftSwapRequestId`・docs/17 を更新対象に修正)。③振替先日の行の自動作成が漏れ → 論点8。④「下書き段階」は存在しない → 論点4とテストの文言を修正。⑤docs/03 3.10 に除去対象の記述が無い → 確定事項8を記録に変更。⑥`emptyBeforeTables`・`config/domain.php` の漏れ → 現状・確定事項・受け入れ条件へ追記。⑦二重申請・承認時の再検証 → 論点7・確定事項6。⑧締め済みの出口 → 論点3。⑨ビューの status・キー → 確定事項2。⑩ガードの呼び出し2箇所 → 確定事項1。テスト(ガード回避の直接操作・月またぎ・リビルド・アーキテクチャテスト)を実在経路に直した。

## 実装結果

コミット: a71f95c(A1・A3 backend)、6e96e11(代休の締め済みテストを月ロックで締める形に修正)、テストの ReadModel 直書き是正(ShiftSwap テスト)。
変更: `LeaveApprovalGuard`(旧 `PaidLeaveApprovalGuard`)、新ビュー `attendance_shift_swap_requests`(migration・Model・Projector・`AttendanceShiftSwapRequests`・`ReleaseReadModelChanges::emptyBeforeTables`)、`SwapEmployeeSchedule`/`SwapEmployeeScheduleHandler`/`EmployeeScheduleOnShiftSwapRequestApprovedReactor`、`ShiftSwappableDayPolicy`、`EmployeeCalendarEntryAssigned.shiftSwapRequestId`・集約の冪等、`ShiftSwapRequestApprover`(承認の記録のみ)、`RequestShiftSwapHandler`(同日付の重複申請を拒否)。docs: 03(3.10)・07・08・16・17(27 は別コミットで新ビューを追記)。
テスト: `MonthSubmitGuardScenarioTest`・`ShiftSwapAttendanceReactorTest`・`AttendanceShiftSwapRequestRebuildTest`・集約の Unit・アーキテクチャテスト。backend 全件(CI条件: `.env`コピー+key:generate+ファイルsqlite+`php artisan test --parallel`)2712件すべてPASS、frontend `npx vitest run --project=unit` 209ファイル・2019件PASS、`npx tsc -b`・`npx oxlint` エラー0。
受け入れ条件: 特別休暇・代休・振替休日の申請中は月次提出422(差戻し・取消後は成功)=シナリオテスト、締め済み月の承認は422で状態不変・申請者の取消で解消=ReactorTest、ShiftSwap は勤怠集約を直接書かない=アーキテクチャテスト。
spec と違えた点: アーキテクチャテストは `RequestShiftSwapHandler` が申請時の検証で `EmployeeCalendarEntry` モデルを読むため、`Aggregate` は ShiftSwap 全体で禁止、モデルは同 Handler の読み取りのみ許可(docs/03 に「残り」として記録)。未実施: `candidates-20261204.md` の A1・A3 の対応済み追記は本日の完了時に追記。E2E は変更箇所なし(backend のみ)。
