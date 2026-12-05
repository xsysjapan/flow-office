# 代休の有効期限を「休日出勤日からN日」にし、システム設定で変更できるようにする

ステータス: 検討中

## 変更要望(原文)
「代休とできる休日の期間をシステム設定で変更できるようにしてください。デフォルトでは3ヶ月としてください。振替休日は年度内ならば特に制限はない想定です。」/「ロジックは休日出勤日からN日に変更してください」/ 単位は「日単位(既定90日)」、期限を過ぎた日を対象日にした申請は「申請時に拒否する」、既に確定済みの付与には「新規の確定分だけ」適用(2026-12-05)。設計レビュー後の論点(拒否の範囲・draft の付与・手動付与)は、確認のダイアログが拒否されたため推奨案を仮決定とし、本文に「仮決定」と明記した。

## 背景・目的
代休の付与の有効期限は現在「月次勤怠の提出時点から N 日後」で、未設定なら無期限、管理画面から変更できない。休日出勤日から一定期間内に取得させる運用にするため、起点を休日出勤日にし、期間を管理画面で設定できるようにする。期限切れの日を対象にした申請が通ってしまう点も直す。振替休日は期間の制限が無い現状のまま(調査済み。年度の制限もコード上に無い)。

## 現状(As-Is)
- 設定: `system_settings.compensatory_leave_valid_days`(integer nullable。migration `2026_08_04_120000_add_compensatory_leave_settings_to_system_settings_table.php:22`)。未設定=無期限(`CompensatoryLeaveAccountAggregate.php:193-197`)。既定値なし(`SystemSetting::current()` の初期値に無い)。API は `PUT /admin/system-settings`(`SystemSettingController.php:65` `nullable|integer|min:1`)。公開 API・Resource(`PublicSystemSettingController:48`、`SystemSettingResource:43`)にも出る。管理画面 `SystemSettingsPage.tsx` に項目なし(代休は `compensatory_leave_requires_approval` のみ)。docs/16 に列の記載なし。
- 起点: 月次勤怠の提出(`ConfirmCompensatoryLeaveGrantsOnAttendanceMonthSubmittedReactor:23-30` が提出イベント時刻を渡し、`ConfirmCompensatoryLeaveGrantsForPeriodHandler:29` が設定を読み、`Aggregate:193-217` で `confirmedAt + validDays`)。確定イベント(`CompensatoryLeaveAccountGrantConfirmed`)に `expiresOn` が入り、過去イベントは書き換わらない。draft の付与は `expiresOn` が null で消化不可(`isUsableOn` :701-704)。グラントごとに `sourceWorkDate` を集約が持つ(:72)。
- 手動付与: `expires_on` を個別指定(`CompensatoryLeaveController:112,155`。valid_days は使わない)。
- 申請: `RequestCompensatoryLeaveHandler:53-57` は取得単位・日付・日数だけを検証し、残数・期限は見ない。承認時(`confirmUsage` :350-391)は失効分を充当せず「未充当」として記録し承認は通す(論点17)。失効した付与は本人の一覧から除外されない(`CompensatoryLeaveController:66` は remaining>0 のみ。管理者の `:86` `grantsForUser` は `user_id` のみで絞る)。失効処理のバッチは見当たらない(grep)。
- docs: `docs/09:974-978`。テスト: `CompensatoryLeaveTest:164-212`、`CompensatoryLeaveAccountAggregateTest:325,701,1056-1074`、`PublicSystemSettingTest:83`。
- 振替休日: 期間・年度の制限は無い(`RequestShiftSwapHandler` の検証に過去日・未来日・年度の制限なし。docs/10:173-183 も一致)。

## 設計前提の検証
- 正データ/派生: 有効期限の正は確定イベントの `expiresOn`(口座集約)。ReadModel の `expires_on` は派生。設定値は確定時に集約へ渡され、イベントに固定される(再生しても同じ結果)。
- 定義と実態: docs/09:976 は「提出時点から N 日後」で実装と一致している。起点の変更は設計の変更であり、docs を先に直す。
- イベントの意味: `CompensatoryLeaveAccountGrantConfirmed` は確定の事実と有効期限を持つ。有効期限の計算の起点を変えるだけで、イベントの形は変えない(旧イベントは旧起点の `expiresOn` のまま)。
- 原因の分類: 設計の見直し(要件の変更)。「期限切れの日の申請が通る」は実装の抜け(論点4)。
- 横展開: 有給(付与から年数)・特別休暇(種別ごとの期限があれば)の期限の起点と申請時の扱いは、本変更の対象外(有給・特別休暇の期限は別の仕組み。要件が出たら別の変更セット)。休暇3種の操作感の統一(§2.25)は、期限切れの付与の一覧からの除外を代休だけに入れるため、有給・特別休暇の一覧が期限切れをどう扱うか(`expires_on` での除外有無)を実装時に確認し、差があれば本 spec に追記してから進める。
- 廃止・統合: `valid_days` の「未設定=無期限」を廃止する(論点2)。使用箇所(docs/09:976・`ConfirmCompensatoryLeaveGrantsForPeriodHandler`・API・Resource・公開 API・テスト)を実装時に全て grep し、取り除く。
- 補正・移行: 既存の確定済みの付与は変えない(ユーザー決定)ので移行・補正は不要。設定の既定値(null→90日)は論点2のとおりコードで解釈し、データは書き換えない。
- 一覧のページング: 既存の一覧のままで変更なし。項目名の論理名: 管理画面の項目名は「代休の有効期間(日)」(日本語)とし、`ui-interaction-patterns` §2.29 に沿って表示名・表示位置をレビューで確認する。

## 仕様検討

### 論点1: 起点と単位
- 選択肢: A. 休日出勤日(`sourceWorkDate`)から N 日(N=設定。単位は日)。B. 現状(月次提出時点から N 日)。
- 決定: A(ユーザー決定。単位は日、既定90日)。有効期限 `expires_on` = `sourceWorkDate + N 日`(当日までは利用可。`isUsableOn` の既存の境界と同じ)。確定時に集約が `sourceWorkDate` から計算する(`CompensatoryLeaveAccountGrantConfirmed` の `expiresOn` に格納)。確定が休日出勤日から N 日を過ぎてから行われた場合(月次提出が遅れた等)は、確定時点で既に失効した付与となる(消化できない)。
- 理由: ユーザー決定。月次提出の時期に左右されず、休日出勤日から一定期間で取得させられる。
- 未確定・要確認事項: なし

### 論点2: 設定の持ち方と既定値
- 選択肢: A. `compensatory_leave_valid_days` を整数(1〜3650)にし、既定90。null での保存は許さない。B. null=無期限を残す。
- 決定: A。コード上、設定が null(既存の行)のときは90日として扱う(定数1か所。データは書き換えない)。管理画面 `SystemSettingsPage` に項目「代休の有効期間(日)」を追加(既存の `compensatory_leave_requires_approval` の近く)。`PUT /admin/system-settings` は `sometimes|integer|min:1|max:3650`(キーを省略すれば変更しない既存の扱い。null は拒否)。DB 列は nullable のまま、新規行(`SystemSetting::current()` の初期値)は90を入れる。90への解釈は `SystemSetting` の1つのヘルパー(`compensatoryLeaveValidDays()`)に置き、公開 API・`SystemSettingResource`・`ConfirmCompensatoryLeaveGrantsForPeriodHandler` が全てこれを通す。監査イベント(`SystemSettingController::update`)の before/after は列の生の値(null のまま)を記録する。
- 理由: ユーザー決定(既定90日、画面から変更)。無期限を残すと「期間の既定」と矛盾する。null を90として解釈すれば、既存データを書き換えずに済む(`system_settings` の更新は監査イベントを同一トランザクションで記録する決まりで、migration では監査を残せないため値を書かない)。
- 未確定・要確認事項: なし

### 論点3: 手動付与の期限
- 決定: 手動付与は個別の `expires_on` を指定できる(`after:work_date`。従来どおり)。指定が無ければ、Handler(`GrantCompensatoryLeaveHandler`・`GrantCompensatoryLeaveToUsersHandler` の両方)が `対象日 + 設定の N 日` を計算してイベント(`ManuallyGranted.expiresOn`)に入れる(設定はイベントに固定され、リビルドで変わらない)。無期限(null)での付与はできなくなる。対象日が N 日より前で最初から失効する付与は、管理画面に警告を表示して付与自体は許す(**仮決定**。レビューで確認)。
- 理由: 手動付与は休日出勤の実績に基づく(日数は勤怠から算出)ので、同じ起点・同じ設定で揃える。個別指定は例外的な運用として残す。
- 未確定・要確認事項: なし

### 論点4: 期限を過ぎた日を対象にした申請
- 選択肢: A. 期限切れの日だけ申請時に拒否。B. 残数不足・未確定まで拒否。C. 現状(承認時に未充当)。
- 決定: A(**仮決定**。ユーザー決定は「期限を過ぎた日を対象にした申請は申請時に拒否」で、残数不足まで拒否する指示ではない。有給・特別休暇は残数不足でも申請を通し承認時に未充当にする方針で、揃える。レビューで確認)。拒否の置き場所は口座文脈の `DesignateCompensatoryLeaveUsageHandler`(`CompensatoryLeaveUsageOnCompensatoryLeaveRequestReactor` が同期で呼ぶ。再申請の経路も同じ Reactor を通る)。確定済みの付与が1件以上あり、そのどれもが対象日より前に期限切れの日が1日でもあれば `DomainRuleException`(422。日本語。「◯月◯日に使える代休がありません(有効期限切れ)」)。連鎖全体が1トランザクションで巻き戻る(原則15・17)。`RequestCompensatoryLeaveHandler` は他文脈のテーブルを読まない。確定済みの付与が1件も無い(draft のみ・付与なし)日は拒否せず、従来どおり通して承認時に未充当(現状のまま)。ワークフロー経由(下書き作成の連鎖)の失敗は、下書き作成の422として申請画面にメッセージを表示する(既存の同種の422と同じ)。
- 理由: ユーザー決定の範囲に絞り、有給・特別休暇の方針(§2.25)と挙動を揃える。複数日・時間単位の累積判定や、申請中の消化の差し引きの問題を持ち込まない。
- 未確定・要確認事項: なし(仮決定は上記のとおり明記)

### 論点5: 期限切れの付与の表示
- 決定: 本人向けの付与一覧(`GET /compensatory-leave/grants/mine`)は期限切れ(`expires_on` が今日より前)で残りのある付与を表示しない(既存の「取消済み・残りなし」を表示しない扱いと同じ)。管理者の一覧(`grantsForUser` は元々 `user_id` のみで絞り、取消済み・失効も返す。現状どおり)は、応答に導出項目 `is_expired`(`expires_on` < 今日)を足し、frontend が状態「期限切れ」を表示する。特別休暇の本人向け一覧(`SpecialLeaveController:235` は `remaining_days > 0` のみ)も期限切れを除外していないため、代休だけ除外して操作感が分かれる場合は、代休の本人向け一覧の除外を見送って管理者一覧の表示のみにする(実装時に確認し、本 spec に追記してから進める)。失効処理のバッチは設けない(期限は判定で扱う)。
- 理由: 本人は使えない付与を見る必要が無い。管理者は付与の履歴を見られる必要がある。
- 未確定・要確認事項: なし

### 論点6: 既存の確定済みの付与と振替休日
- 決定: 既存の確定済み付与は変えない(確定イベントに固定された `expiresOn` のまま。ユーザー決定)。振替休日は変更なし(期間・年度の制限は設けない。ユーザーの想定どおり現状の制限が無いことを確認済み)。
- 理由: ユーザー決定と調査結果。
- 未確定・要確認事項: なし

### 論点7: draft の付与と実質の取得期間
- 選択肢: A. 既定90日のまま、影響を docs に明記し、リリース時点で未確定の draft はリリース前に月次提出を済ませる運用にする。B. draft の付与も期限内なら消化可能にする(別の挙動変更)。
- 決定: A(**仮決定**。レビューで確認)。draft は月次提出まで消化できず、提出期限日(`attendance_submission_deadline_day`)は翌月のため、90日のうち30〜60日が使えないまま過ぎうる。確定が休日出勤日から N 日を過ぎた付与は、確定時点で失効済みとなり、管理者の一覧に「期限切れ」と出る(通知は設けない)。`docs/27` のリリース手順に、リリース前に未確定の draft の月次提出を済ませる注意を書く。
- 理由: B は確定前の勤怠の変更が付与に影響する設計の変更が大きい。今回の範囲を、起点・設定・期限切れの拒否に絞る。
- 未確定・要確認事項: なし(仮決定は上記のとおり明記)

## 仕様確定事項(まとめ)
1. `ConfirmCompensatoryLeaveGrantsForPeriodHandler`・`CompensatoryLeaveAccountAggregate::confirmGrantsForPeriod`: `validDays`(Handler が `SystemSetting::compensatoryLeaveValidDays()` から渡す)で、確定する各 Grant ごとに `sourceWorkDate + validDays` を計算してイベントの `expiresOn` に入れる(現状の全 Grant 共通の1値と提出時点の起点を廃止)。1回の月次提出に複数の休日出勤日の Grant が含まれても、それぞれの日付から計算する。
2. `SystemSetting`(ヘルパー `compensatoryLeaveValidDays()` と新規行の既定90)・`SystemSettingController`(`sometimes|integer|min:1|max:3650`)・`SystemSettingResource`・`PublicSystemSettingController`: 論点2のとおり。OpenAPI を更新。
3. frontend `SystemSettingsPage`: 「代休の有効期間(日)」を追加(保存・エラー表示・test・story)。公開設定の型・hook に反映。
4. 手動付与(`GrantCompensatoryLeaveHandler`・`GrantCompensatoryLeaveToUsersHandler`): 論点3のとおり(既定の計算・無期限の廃止・警告)。
5. `DesignateCompensatoryLeaveUsageHandler`(口座文脈): 論点4の判定を追加(422)。`RequestCompensatoryLeaveHandler` は変えない。
6. 本人向け付与一覧の期限切れの除外(論点5の条件つき)・管理者一覧の `is_expired`。frontend の一覧の状態表示(期限切れ)。
7. docs の更新(下記)。

### テストケース(`domain-test`)
- 集約: `sourceWorkDate + N` の `expiresOn`(1回の確定に複数の休日出勤日)、当日までは使える・翌日は使えない、確定が遅れて既に失効している付与、設定 null(=90)、設定変更後の新規確定のみに効き既存の確定分は不変(設定変更後のリビルドで確定済み Grant の `expiresOn` が変わらない)。
- シナリオ(PHPUnit): 休日出勤の勤怠→月次提出→確定→期限内の日の申請が通る/期限切れの日の申請(期間・複数日の一部が期限切れの場合、再申請、ワークフロー経由を含む)が422で全文脈が変わらない/失効日当日は通る/残数不足・draft のみ・付与なしの日は従来どおり通り承認時に未充当/承認の間に期限が来た場合も承認時に未充当。リビルドで同じ結果。手動付与(個別 `expires_on` あり・なし、一括、対象日が N 日より前の警告)。
- API: `PUT /admin/system-settings` の `compensatory_leave_valid_days`(1〜3650・null/0/3651 は422、キー省略で変更なし)、公開 API・Resource の null→90、監査イベントの before/after(列の生の値)、管理者一覧の `is_expired`。
- frontend(Vitest): 設定画面の項目の表示・保存・エラー。

## 受け入れ条件
- 管理画面から代休の有効期間(日、既定90)を変更でき、新しく確定する付与の有効期限が「休日出勤日 + 設定の日数」になる。
- 期限切れの日(確定済みの付与がすべて対象日より前に失効している日)を対象にした代休の申請が422になり、期限内の日の申請は通る。残数不足・draft のみの日の申請は従来どおり(承認時に未充当)で、有給・特別休暇と揃う。
- 既存の確定済み付与の有効期限は変わらない。振替休日の挙動は変わらない。
- 上記のテストと既存の代休・リビルド系テストが全てPASSする。

## 対象外
有給・特別休暇の期限の起点、振替休日の期間・年度の制限、失効処理のバッチ、既存の確定済み付与の期限の作り直し、産休などの非在籍区間(別の候補)。

## ドキュメントへの影響
`docs/09-usecases-paid-leave.md`(代休の期限の起点・申請時の拒否・期限切れの表示。期限・消化可否の記述を全箇所 grep して直す)、`docs/16-database-schema.md`(`system_settings.compensatory_leave_valid_days` を追記)、`docs/17-events.md`(`GrantConfirmed` の `expiresOn` の起点。旧イベントは提出時点起点のまま混在する旨を注記)、`docs/27-release-runbook.md`(リリース前に未確定の draft の月次提出を済ませる注意)、設定の一覧・管理画面の記述(`docs/18-ui-guidelines.md` ほか該当章)、`candidates-20261204.md`(E3: 産休などの非在籍区間を追加)。

## モック・アセット
なし

## 実装対象
`backend/app/Domain/CompensatoryLeaveAccount/{Handlers,Aggregates...}`、`backend/app/Domain/CompensatoryLeave/Handlers/RequestCompensatoryLeaveHandler.php`、`backend/app/Models/SystemSetting.php`、`backend/app/Http/Controllers/Api/{SystemSettingController,PublicSystemSettingController,CompensatoryLeaveController}.php`、`SystemSettingResource`、`backend/tests`、`frontend/src/pages/admin/SystemSettingsPage.tsx` と型・hook・test・story、代休の一覧画面の表示。

## 検証方法
`cd backend && php artisan test --filter='CompensatoryLeave|SystemSetting|ReadModelRebuild'`、`cd frontend && npx vitest run src/pages/admin src/pages/compensatoryLeave`、変えた画面を通る E2E spec のみ。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: ①申請時拒否の置き場所(原則15・再申請の経路) → 論点4を口座文脈の `DesignateCompensatoryLeaveUsageHandler` に変更。②残数不足・未確定まで拒否はユーザー決定を超え、有給・特別休暇と逆 → 期限切れのみに絞った(**仮決定**)。③複数日・時間単位の累積判定 → 期限切れのみにして累積問題を避けた。④draft の付与の失効 → 論点7(**仮決定**。リリース手順に注意)。⑤管理者一覧の現状記述の誤り → 訂正し `is_expired` を設計。⑥手動付与の無期限廃止・対象日が古い場合・2つの Handler → 論点3(**仮決定**)。⑦`required` と省略の矛盾 → `sometimes`。⑧null→90 の理由・置き場所・監査の before/after → 論点2。⑨確定の Grant ごとの計算 → 確定事項1。⑩docs の更新箇所 → docs への影響を拡充。⑪特別休暇の一覧との整合 → 論点5。テストの抜けを追加。
- 2026-12-05 ユーザー指示により保留(代休のフローをさらに検討するため。仕様の再検討が済むまで実装しない)。
- 仮決定の3点(拒否の範囲・draft の付与・手動付与)は、確認のダイアログが拒否されたため推奨案で進めた。レビューで変更があれば更新する。

## 実装結果
未着手
