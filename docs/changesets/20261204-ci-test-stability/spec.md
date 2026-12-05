# ci-test-stability(CI でだけ失敗するテスト3件の修正)

ステータス: 完了

## 症状(GitHub Actions、2026-12-04)
- Backend Tests(`tests` ジョブ。`migrate-mysql` は成功): `CorrectionPendingCompletionTest`(5件。「Failed asserting that 2 is identical to 0」など)と `LeaveRequestEntrypointsTest > direct request…`(「申請→承認の連鎖のイベントの並びが変更前と同じ」)が失敗。ローカルの `DB_DATABASE=:memory:` では全件成功。
- Frontend Build(単体テスト): `ExpensePagesGuard.test.tsx > ExpenseClaimNewPage: step back with input and 編集をやめる moves both the URL and the step (one dialog)` が `expect(screen.getByTestId('search')).toHaveTextContent(/^$/)` で失敗(実際は `?mode=bulk`)。

## 原因と修正方針
1. `CorrectionPendingCompletionTest`: クエリ数を数えて「走査しない=0件」を確かめているが、CI ではキャッシュのストアが `array` でない(DB キャッシュ等)ため、キャッシュの読み書きのクエリが数に入る。前例: `CorrectionPendingMaintenanceTest` の同じ問題(「`stored_events` へのクエリが無いこと」だけを見る形に直した)。→ テスト側でキャッシュのストアを `array` に固定する(`config(['cache.default' => 'array'])` を setUp で。`Cache::lock` も array で動くこと)とともに、数えるクエリを検出器が読む表(`stored_events` ほか)に絞る。実装は変えない。
2. `LeaveRequestEntrypointsTest`: `special_leave.requested` に反応する独立した2つの Reactor(勤怠の `attendance_day.created`・`calculated` と、特別休暇口座の `usage_designated`)の実行順は、Reactor の登録(クラスの探索)の順で、環境により異なる。これは独立した反応の順であり、仕様ではない。→ テストは、独立した反応の相対順を要求せず、「`special_leave.requested` が最初・`request_approved` と `usage_confirmed` が最後・間に勤怠の2つと口座の1つが全て含まれる」を確かめる形に直す(順序に意味がある所だけ固定)。他の `LeaveRequestEntrypointsTest` の同種の比較も確認する。
3. `ExpensePagesGuard.test.tsx`: URL の更新(`navigate`)が非同期で、アサーションの時点でまだ `?mode=bulk` が残る(タイミング依存。CI の遅い環境で顕在化)。→ `await waitFor(() => expect(...).toHaveTextContent(/^$/))` にする。同ファイルと近い `*Guard.test.tsx` の同種の即時アサーション(URL・search の `toHaveTextContent`)も `waitFor` に直す。

## 受け入れ条件
- 上の3件が、ローカルとキャッシュのストアを変えた環境(`CACHE_STORE=database`)の両方で通る。
- backend・frontend の全件が failed 0。

## 検証方法
- backend: `DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`(全件)と、`CACHE_STORE=database` で対象のテストファイルを実行。frontend: `npx vitest run --project=unit`、対象ファイルを3回連続。

## 実装結果
- 1: `backend/tests/Feature/EventSourcing/CorrectionPendingCompletionTest.php`。setUp で `config(['cache.default' => 'array'])`、数えるクエリを検出器が読む表(`stored_events`・`paid_leave_grant_rules`・`special_leave_grant_rules`・`special_leave_types`)に限定(`DETECTOR_TABLES`)。修正前は `CACHE_STORE=database` で5件失敗(原因のとおり)、修正後は8件通過。実装コードは変更なし。
- 2: `backend/tests/Feature/Leave/LeaveRequestEntrypointsTest.php`。`EXPECTED_DIRECT_REQUEST_EVENTS` を先頭(申請)・`middle`(勤怠2つと口座の反応)・`last`(承認・確定など)に分け、`assertDirectRequestEventChain` で middle/last の中は順不同に比較。他の Leave テストに、独立した反応の相対順に依存する厳密比較は見当たらなかった(`LeaveCancellationRequestScenarioTest` の取消申請→取消終了は同一集約の連続で、因果があるため変更なし)。
- 3: `frontend/src/pages/expense/ExpensePagesGuard.test.tsx` の `search` のアサートを `waitFor` に。`frontend/src/pages/admin/RoleDefinitionGuard.test.tsx` は navigate 後の `router.state.location.search` を `waitFor` に(編集を続ける側は navigate しないため即時のまま)。`getByTestId('search')` を使う他のGuardテストは無し。
- 検証: backend 全件 `DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress` → 2707 passed、failed 0。対象2ファイルを `CACHE_STORE=database` でも通過(39件)。frontend `npx vitest run --project=unit src/pages/expense` を3回連続で通過(128件)。全件 1947 passed。
- 対象外: 実装コード(backend/app・frontend/src のテスト以外)は未変更。
