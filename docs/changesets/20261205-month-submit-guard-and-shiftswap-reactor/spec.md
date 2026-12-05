# 月次勤怠の提出ガードを全休暇・振替休日へ広げ、振替休日の承認を勤怠の Reactor にする(候補 A1・A3)

ステータス: 検討中

## 変更要望(原文)
「A1、A3、A7はそのまま対応をお願いします。」(候補 A3 の範囲は「Reactor化まで」、下書き段階の振替休日は「ブロックする」とユーザーが回答。2026-12-05)

## 背景・目的
特別休暇・代休・振替休日が申請中の月でも月次勤怠を提出でき、提出後はその承認・差戻しが締め判定で422になり動かせなくなる(A1)。振替休日の承認は勤怠の集約を直接書き換え(原則15違反)、承認時の締め判定が無い(A3)。

## 現状(As-Is)
- `backend/app/Domain/Attendance/Services/PaidLeaveApprovalGuard.php`: 申請中は有給のみ(`AttendanceDayLeaves::hasSubmittedOfKindIn(..., KIND_PAID, ...)`)。取消申請中は3種とも見ている。判定元は勤怠文脈の ReadModel `attendance_day_leaves`(3種とも `AttendanceDayLeaveProjector` が作る)。
- 呼び出し元: `AttendanceController::submitMonth`(:828、Controller に判定。B1)と `SubmitAttendanceMonthHandler`。
- 振替休日: `ShiftSwap/Services/ShiftSwapRequestApprover.php` が `employee_calendar_entries` を読み `EmployeeCalendarEntryAggregate` を直接 `assign`(L59, L77)。承認時の締め判定なし。締め判定は申請時(`RequestShiftSwapHandler::assertSwappable` L126-127,170)のみ。承認は `ShiftSwapApprovalOnWorkflowRequestApprovedReactor` → `ApproveShiftSwapRequestHandler`、承認不要の直接申請は `RequestShiftSwapHandler:150`。
- 休暇の承認の先例: `RecalculateAttendanceDayForLeaveHandler:38` が `AttendanceEditGuard::assertMutable`、失敗は `DomainRuleException`(422)で連鎖全体を取り消す。
- 既存テスト: `tests/Feature/Attendance/AttendanceLeaveScenarioTest.php`(有給の申請中ブロック。メッセージ完全一致 L515)、`tests/Feature/ShiftSwap/ShiftSwapRequestTest.php`。

## 設計前提の検証
- 正データ/派生: 勤務予定の正は `employee_calendar_entries`(`EmployeeCalendarEntryAggregate`)。振替休日の申請の状態は ShiftSwap 文脈の `shift_swap_requests`(ReadModel)。月次提出ガードがそれを直接読むと原則15違反なので、勤怠文脈に読み取りビューを持つ(`attendance_day_leaves` と同じ流儀)。
- 定義と実態: `ShiftSwapRequested` は下書き作成時(`ShiftSwapRequestOnWorkflowRequestDraftedReactor` 経由)に出て申請中(SUBMITTED)扱いになる。ユーザー決定により、この下書き段階からブロック対象にする。
- イベントの意味: 既存4イベント(Requested/Approved/Returned/Cancelled)で足りる見込み。実装時に payload(対象日・振替先日・申請者)の不足を確認し、不足なら**先に本 spec を更新**する。
- 原因の分類: A1 は実装のミス(種別の絞りすぎ)。A3 は設計の誤り(原則15違反)なので、対症療法(承認時に締め判定だけ足す)ではなく Reactor 化を選ぶ(ユーザー決定)。
- 横展開: 休暇3種は A1 で揃える。他に承認で勤怠を直接書く経路は ShiftSwap のみ(調査済み)。`ui-interaction-patterns` §2.25 の操作感の統一は UI 変更なしのため対象外。
- 廃止・統合: なし。補正・移行: なし(既存イベントの読み替えのみ)。ビュー新設なので Projector リビルドで再生成できること。
- 一覧のページング: 一覧の新設なし。画面の項目名: 画面追加なし(422メッセージのみ、日本語)。

## 仕様検討

### 論点1: A1 のガードの範囲
- 選択肢: A. 有給・特別休暇・代休の3種の申請中をブロック。B. 有給のみのまま(現状)。
- 決定: A。
- 理由: 提出後に承認も差戻しも動かせなくなる詰みを防ぐ。取消申請中は既に3種を見ている。
- 未確定・要確認事項: なし

### 論点2: A3 の承認の実行場所
- 選択肢: A. 承認時に ShiftSwap 側へ `AttendanceEditGuard` を足すだけ。B. `ShiftSwapRequestApproved` を勤怠文脈の Reactor が受け、勤怠の Command で勤務予定を入れ替える。
- 決定: B(ユーザー決定)。
- 理由: 原則15。勤怠の集約は勤怠文脈だけが書き、締め判定も勤怠側(`AttendanceEditGuard`)で行う。
- 未確定・要確認事項: なし

### 論点3: 承認時に締め済みの月だった場合
- 選択肢: A. 422で承認の連鎖全体を取り消す(休暇の先例)。B. 承認だけ通し入れ替えをしない。
- 決定: A。
- 理由: B は「承認済みなのに予定が変わらない」不整合を作る。先例と同じ。
- 未確定・要確認事項: なし

### 論点4: 下書き段階の振替休日
- 決定: ブロックする(ユーザー決定)。`ShiftSwapRequested` で行を作り、Approved/Returned/Cancelled で申請中を解く。下書きを放置すると月次提出できないが、本人が取り下げ・取消で解消できる。
- 理由: ユーザー指示。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
1. `PaidLeaveApprovalGuard`(名称は `LeaveApprovalGuard` 等へ改名可。呼び出し元を全て追随)は、有給・特別休暇・代休のいずれかの申請中(`attendance_day_leaves.request_status = submitted`)がその月にあれば `DomainRuleException`。メッセージは種類に依らない「未承認の休暇申請(または振替休日の申請)があるため…」とし、`AttendanceLeaveScenarioTest` の完全一致アサートを更新。
2. 勤怠文脈に ReadModel `attendance_shift_swap_requests`(workflow/shift swap request id・employee_id・target_date・substitute_date・status[pending/closed])と Projector を新設(マイグレーション、`docs/16`、Projector のリビルド対象登録、`ReadModelRebuilder`/Fingerprinter の対象に追加)。`ShiftSwapRequested`→pending、`Approved/Returned/Cancelled`→closed。
3. ガードは、その社員の pending で target_date または substitute_date が対象月に入るものがあれば拒否する。問い合わせは `Attendance/Support/` に置く。
4. `ShiftSwapRequestApprover::approve` から `EmployeeCalendarEntryAggregate` の読み書きを除去する。`ApproveShiftSwapRequestHandler` は ShiftSwap 側の承認の事実(`ShiftSwapRequestApproved`)の記録だけを行う。`RequestShiftSwapHandler:150` の承認不要の直接申請も同じ流れにする。
5. 勤怠文脈に Reactor(`...OnShiftSwapRequestApprovedReactor`)を新設し、`ShiftSwapRequestApproved` を受けて勤怠の Command(例 `SwapEmployeeSchedule`)を発行。Handler は対象日・振替先日の両方に `AttendanceEditGuard::assertMutable` を通してから `EmployeeCalendarEntryAggregate` で入れ替える。Command は冪等(同じ申請IDで再実行しても二重に入れ替えない。適用済みを集約のイベントで判定)。
6. `AttendanceController::submitMonth` の判定の移動(B1)は本変更では行わない(挙動は同じガードを呼ぶまま)。
7. `docs/03-architecture.md` 3.10 の既存の例外から ShiftSwap の記述を除く(是正済み)。

### テストケース(`domain-test`)
- ガード単体: 有給/特別休暇/代休/振替休日(target・substitute のどちらでも)の申請中で拒否、他月・差戻し後・承認後・取消後は許可。
- シナリオ(PHPUnit): 特別休暇の申請→月次提出が422→差戻し→提出成功。代休も同様。振替休日の下書き→提出が422→取消→提出成功。
- シナリオ: 振替休日の申請→(月を締める。ガードを回避する直接操作)→承認が422で、勤務予定・`shift_swap_requests` が変わらず、全文脈の状態が承認前のまま。
- シナリオ: 通常の承認で両日の勤務予定が入れ替わる/承認不要の直接申請でも入れ替わる/Reactor の再実行で二重に入れ替わらない/Projector リビルドで `attendance_shift_swap_requests` が一致。

## 受け入れ条件
- 特別休暇・代休・振替休日(下書き含む)が申請中の月は月次提出が422になり、差戻し・取消で解消すると提出できる。
- 締め済みの月に対する振替休日の承認は422で、勤務予定は変わらない。
- 振替休日の承認で勤怠集約を書くのは勤怠文脈の Reactor/Handler のみで、`ShiftSwapRequestApprover` は `EmployeeCalendar*` を参照しない(grep で確認)。
- 上記のテストと既存の ShiftSwap・Attendance・ReadModel リビルド系テストが全てPASSする。

## 対象外
B1(Controller の承認要否判定)、B2・B3、振替休日の UI 変更、承認イベントの取り消し(原則13)。

## ドキュメントへの影響
`docs/16-database-schema.md`(新ビュー)、`docs/17-events.md`(購読関係。イベント自体は不変)、`docs/03-architecture.md` 3.10、`docs/08-usecases-calendar-shift.md`(振替休日の承認・締め)と `docs/07-usecases-attendance.md`(月次提出の条件)の該当UC。`candidates-20261204.md` の A1・A3 に対応済みを追記。

## モック・アセット
なし

## 実装対象
`backend/app/Domain/Attendance/{Services,Support,Projectors,Reactors,Commands,Handlers}`、`backend/app/Domain/ShiftSwap/{Services,Handlers}`、`backend/database/migrations`、`backend/app/Models`、`config/event-sourcing.php`(Projector/Reactor 登録)、リビルド関連の登録、`backend/tests/Feature/{Attendance,ShiftSwap}`。

## 検証方法
`cd backend && php artisan test --filter='Attendance|ShiftSwap|ReadModelRebuild'`(最後にバックエンド全体)。

## レビュー履歴
初版(2026-12-05)

## 実装結果
未着手
