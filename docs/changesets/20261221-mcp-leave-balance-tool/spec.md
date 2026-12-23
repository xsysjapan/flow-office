# MCPで有給の残日数を確認できるようにする

- 日付: 2026-12-21
- ステータス: 完了
- 要望(ユーザー 2026-12-21): AIに有給を調べてもらったところ「MCPに有給の残日数を直接返す操作が無い(有給申請の一覧しか取れない)」と返された。

> **置き換え(2026-12-21 追記)**: 本変更の`GET /paid-leave/balance/mine`は`GET /leave/balance/mine`に置き換えて削除した(旧互換なし)。応答は有給の`paid`ブロックとして`{paid:{total_remaining_days,grants}, special, compensatory}`の一部になる。残数に算入する付与は期限内のみ(期限切れは除外)。詳細は`docs/changesets/20261221-my-overview-and-leave-coverage/spec.md`。以下の本文は置き換え前の記録として残す。

## 現状(調査済みの事実)
- backendには `GET /paid-leave/grants/mine`(`ability:leave:self:read`)があり、本人の有効(active)で残日数のある付与(granted_on・expires_on・granted_days・used_days・remaining_days)を返す。同 `GET /paid-leave/history/mine`(同ability)に有給履歴がある。
- mcpのツールは有給では `get_my_leave_requests`(申請一覧)だけ。残日数・付与の確認手段が無い。

## 決定
- mcpに読み取りツール `get_my_leave_balance`(必要スコープ `leave:self:read`)を追加する。新設する `GET /paid-leave/balance/mine`(`ability:leave:self:read`)を呼び、応答をそのまま返す。応答は `{data:{total_remaining_days, grants:[PaidLeaveGrantResource…]}}`(grantsは`/paid-leave/grants/mine`と同じ条件=本人のactiveで残日数のある付与・期限の昇順。`total_remaining_days`はその残日数の合計で、**backendで計算**する=原則11)。**既存の`/paid-leave/grants/mine`の応答(配列)は変えない**(frontendの`MyPaidLeavePage`が配列を前提にしているため。実装調査で判明)。付与の選び方は同じクエリを共有して二重定義しない。
- ツールの説明に「付与ごとの残日数と有効期限、合計残日数を返す。有給の残日数を聞かれたらこれを使う」旨を書き、`get_my_leave_requests`の説明に「残日数は`get_my_leave_balance`」を足す。
- 遅延読み込み: 直接公開(DIRECT)には入れず`search_tools`配下(deferred)に置く(一覧の上限`TOOLS_LIST_MAX_BYTES`を守る。ただし「有給」「残日数」で`search_tools`に見つかること)。
- 有給履歴ツールは今回は対象外。

## テスト
- backend: `/paid-leave/balance/mine` の `data.total_remaining_days`(複数付与の合計・付与なしは0・取消済み/残り0を含めない)。限定トークン(`leave:self:read`)で取得でき、無ければ403。`/paid-leave/grants/mine`が従来どおり配列を返すこと(回帰)。契約フィクスチャ(`tests/Contracts/mcp`)を追加。
- mcp: ツールが契約どおりの形で呼ぶ・返す、`leave:self:read`が無いと拒否、`search_tools`で「有給の残日数」から見つかる、`ToolScopeCoverageTest`の表に追加、`LazyLoadingTest`が通る。
- frontend: 変更なし(既存の`/paid-leave/grants/mine`利用箇所のテストが通ること)。

## ドキュメントへの影響
- docs/25(ツール表)・docs/09(UC-P003相当の応答)・mcp/README.md・OpenAPI。
