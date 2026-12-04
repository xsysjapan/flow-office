# ci-test-stability(CI でだけ失敗するテスト3件の修正)

ステータス: 実装中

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
未着手
