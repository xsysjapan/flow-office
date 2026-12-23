# MCP連携の失効ポリシーをMCP仕様に合わせ、再発防止策を入れる(不具合修正)

- 日付: 2026-12-23
- ステータス: 実装中(ユーザー指示 2026-12-23「MCPのプロトコルに合わせて修正してください。今後再発しないように対策案を検討してください」)
- 起点: 本番(Muse)で、2026-12-21に開通した接続が12-22 12:58頃から`401 {"message":"Unauthenticated."}`になり、再接続後も回復しない(ログ・DBは未入手。コードのロジック調査による)。

## 1. 事実(コード調査。原因の断定ではない)
1. mcpは、backendが**401または403**を返すと、そのユーザー×クライアントのPassportのaccess・refreshトークンを**すべて失効**し、`mcp_user_backend_tokens`の行も削除する(`BackendApiClient::request`→`BackendSession::revokeIfBackendRejected`→`TokenRevoker`、`BackendLinkChecker`)。復旧は再承認のみ。
2. backendの403は「トークン無効」ではなく**権限・機能・アカウント状態**でも返る(`permission:`・`feature.route`(`EnsureRouteFeatureAccess`)・`ability:`・`account.active`)。これらは時間・管理操作で変わる状態である。**1回の403で連携全体が永続失効する**ため、昨日通り今日止まる(機能の一時停止・ロール/所属の変更・期限到来など)現象と、再承認後も同じ権限状態なら即再失効する現象を説明できる。
3. 機能判定の食い違い: mcpの`BackendSession::hasEffectiveAccess`は`attendance:self:read`を`attendance.entry`または`attendance.timesheet`で通すが、backendの`/attendance/months/*`は`attendance.timesheet`を要求する(`EnsureRouteFeatureAccess::featureFor`)。entryだけ持つ利用者は、承認も通りツールも見えるが、月次読み取りツールの呼び出しで403→永続失効する。
4. `BackendApiClient`にタイムアウトの指定がなく(Laravel既定30秒)、AIクライアントのタイムアウトより長い。打刻は実行されたのに応答だけ失われうる。
5. 失効した事実の記録(理由・拒否したbackendのパス・ステータス)が残らず、再発時に原因を後から特定できない。
6. MCP仕様(2026-07-28版を調査担当がウェブで取得。原文の直接確認は未): トークンが無効・期限切れは**401**(MUST)、スコープ・権限不足は**403**(SHOULD。クライアントは再認可を試みる)。権限不足はトークンの失効を意味しない。認証・スコープの失敗はHTTP層で表し、業務上の拒否は`isError`のツール結果にしてよい。

## 2. 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 失効の契機 | backendが**401**を返したときだけ、従来どおり失効する(`EnsureTokenNotRevoked`の`invalid_token` 401も従来どおり)。**403では失効しない** | 仕様どおり401=トークン無効、403=権限不足。権限状態の一時的な変化で連携を壊さない |
| 2 | 403の扱い | ツール呼び出し: ツールのエラー(`isError`)として返す(`flow-office APIエラー(HTTP 403): 〜`)。`/access/me`が403: ツール一覧は出さず(`shouldRegister`がfalse)、実行は「現在この操作は許可されていません」のツールエラー。いずれも連携・トークンは保持。監査は`forbidden` | 決定1。権限が戻れば次の呼び出しから使える |
| 3 | 例外: アカウント無効(退職・無効化) | backendの`EnsureActiveAccount`の403に、機械可読な`error_code: "account_inactive"`を加える(メッセージ・ステータスは従来どおり)。mcpは**401、または403かつ`error_code=account_inactive`**のときだけ失効する | 「退職・無効化で即時に拒否する」(docs/25)の既存の安全側の仕様を保つ。文言一致の判定はしない |
| 4 | リフレッシュ時の確認(`BackendLinkChecker`) | 同じ条件(401、または403+`account_inactive`)でのみ`invalid_grant`・失効にする。それ以外の403・5xx・タイムアウトはリフレッシュを通す | 決定1と同じ。リフレッシュ失敗で復旧不能にしない |
| 5 | 機能判定の食い違い | ツールに任意の`requiredFeatures(): string[]`(全て必要)を足し、`hasEffectiveAccess`は定義があればそれを使う(無ければ従来のスコープ由来)。`GetMyAttendanceDayTool`・`GetMyAttendanceMonthTool`・`GetMyMonthlySummaryTool`・`GetMyMonthlyAttendanceStatusTool`は`['attendance.timesheet']`。他の読み取りツールが呼ぶbackendルートの要件は、実装時に`EnsureRouteFeatureAccess::featureFor`・`routes/api.php`で照合し、食い違うものを同様に定義する(結果を報告する) | 現状の食い違いを解消。403が非破壊になるため、残る食い違いは「ツールが隠れる/ツールエラー」にとどまる |
| 6 | タイムアウト | `BackendApiClient`に接続5秒・全体20秒(設定`mcp.backend_timeout_seconds`・`mcp.backend_connect_timeout_seconds`)を設ける。接続失敗・タイムアウト(`ConnectionException`)は、ツールのエラー「flow-officeの応答がタイムアウトしました。操作は実行済みの可能性があります。再実行する前に、現在の状態を確認してください。」(結果`backend_error`)。失効はしない | 打刻等で結果不明のまま二重実行されるのを防ぐ。AI側に確認を促す |
| 7 | 監査(原因の特定) | `mcp_audit_logs`に`backend_status`(smallint null)・`backend_path`(string 255 null。クエリ文字列を除いたパス、`{}`化はしない)を追加する新規migration。ツール呼び出しで拒否・失敗があれば最初の失敗のステータス・パスを記録。**失効したときは必ず`result='revoked'`の行を記録**(`tool_name`は契機に応じ`tools/list`・実ツール名・`oauth/refresh`、`backend_status`・`backend_path`付き)。トークン・入力値・クエリは保存しない | 再発時に、いつ・何が・何番で拒否して失効したかを後から確定できる |
| 8 | 調査手順の文書化 | `docs/27-release-runbook.md`に「MCP連携が401になったとき」の節を追加(401の本文別の意味、確認するテーブルとSQL、`revoked`行の見方、再接続の案内、二重打刻の確認) | ログがすぐ用意できない状況でも調べられるようにする |
| 9 | 回帰テスト | 403(`account_inactive`以外)でトークンが失効しない、`account_inactive`と401で失効する、リフレッシュ時も同様、`/access/me`403でツール一覧が空になる(失効しない)、機能の食い違い(entryのみ→月次ツール非表示)、タイムアウトの文言・非失効、監査の`revoked`行・`backend_*`列、`SecretsNotLoggedTest`が通る。既存の「401/403で失効する」テストは仕様どおりに改める(旧仕様は残さない) | 原則16 |

## 2.1 独立設計レビューの反映(§2の決定を次のとおり修正・追加する。矛盾する場合はこの節が優先)
レビューは実コードで検証済み(旧仕様が残るテスト・コメント・ドキュメントの洗い出し、全ツールのルート突き合わせを含む)。

| # | 修正 | 内容 |
|---|---|---|
| 2' | 失効する条件(決定1・2・3・4を統合) | 失効するのは次のいずれかのみ。**(a) backendが401**、**(b) 403かつ`error_code=account_inactive`**、**(c) `/access/me`(ツール実行前の確認・リフレッシュ時の確認)が403**(`/access/me`の403は`account.active`か`ability:profile:self:read`欠落のみで、時間で回復しない=この連携ではツールを一切使えない状態のため、利用者が再接続できるよう失効する)。それ以外のルートの403(機能停止・権限不足・ルート固有のability不足)は失効しない。5xx・タイムアウトも失効しない。アカウント状態のうち`suspended`・`pending`も(b)で失効する(再承認で復帰する) |
| 5' | 機能・権限の宣言を全ツールに拡張 | ツールに`requiredFeatures(): string[]`(全て必要)と`requiredPermissions(): string[]`(全て必要)を足す。`hasEffectiveAccess`は**スコープ名からの推定をやめ**、この宣言だけを検査する(宣言の無いツールは機能・権限の検査なし)。宣言は、各ツールが実際に呼ぶbackendルートの要件(下表)とする |
| 6' | タイムアウト・結果不明 | `BackendApiClient`は接続失敗・タイムアウトを`BackendUnreachableException`(`ConnectionException`のラップ。HTTPメソッドを持つ)で投げる。値は設定で分ける: **本体**=接続5秒・全体20秒(`mcp.backend_timeout_seconds`/`backend_connect_timeout_seconds`)、**確認(`/access/me`・`BackendLinkChecker`)**=接続3秒・全体8秒(`mcp.backend_probe_timeout_seconds`/`backend_probe_connect_timeout_seconds`)。文言: 確認で到達不能=「flow-officeの応答がありません。操作は実行していません。時間をおいて再試行してください。」、本体のPOST/PUT/DELETEのタイムアウト=「flow-officeの応答がタイムアウトしました。操作は実行済みの可能性があります。再実行する前に現在の状態を確認してください。」、本体のGET=「flow-officeの応答がタイムアウトしました。操作は変更していません。再試行できます。」(いずれも結果`backend_error`)。`FlowOfficeTool::handle`に専用catchを`BackendApiException`の次・`ToolFailure`と`Throwable`の前に置く。`AttendanceDraftDayApplier`は書き込み(POST/PUT)の`BackendUnreachableException`を`REJECTED`/`DOMAIN_RULE_VIOLATION`に化けさせず、既存の結果不明を表す状態(`UNKNOWN_RESULT`があればそれ。無ければ実装を止めて報告)で返し、再実行前の確認を促す |
| 7' | 監査 | 失効の記録は**1リクエストにつき最大1行**(`BackendSession`に記録済みフラグ。`revokeIfBackendRejected`は初回だけ`TokenRevoker`と監査を実行)。ツール実行中の失効は、そのリクエストの`forbidden`行を書かず`result='revoked'`(`tool_name`=実ツール名)の1行に置き換える。`tools/list`は`tool_name='tools/list'`、検索系は`'search_tools'`、リフレッシュ時は`'oauth/refresh'`(`request_id`は新規UUID。`mcp_user_id`・`client_id`を渡す専用メソッド`McpAuditLog::recordRevocation`)。`McpAuditLog::$fillable`に2列を追加。`backend_path`は、クエリ文字列を除き、**数値・UUIDのセグメントを`{id}`に置換**して保存(年月はそのまま)。`revoked`行は`mcp:prune-audit-logs`で365日保持(他は従来どおり90日。設定`mcp.audit_revoked_retention_days`)。書き込みは`audit`と同様にtry/catchで保護し、DBトランザクションの外で行う |
| 3' | `error_code`の実装 | `EnsureActiveAccount`をミドルウェア内で`response()->json(['message'=>既存の文言,'error_code'=>'account_inactive'], 403)`に改める(`abort_unless`は本文を足せない)。契約テスト`McpContractTest`に`access_me__account_inactive.json`を追加(`UPDATE_CONTRACTS=1`で生成。手編集しない)。OpenAPIの該当403説明に`error_code`を追記。**デプロイは backend を先にする**(mcpが先だと退職者の連携が失効しない)。runbookに明記 |
| 10 | 追加の文書・理由 | 403を`isError`のツール結果(JSON-RPCはHTTP 200)で返すのは、仕様の「業務上の拒否はisErrorでよい」に沿い、かつクライアントに再認可を起こさせないため(HTTP 403 `insufficient_scope`は返さない)。401の失効は設定ミス等でbackendが一時的に401を返す場合も全連携が失効しうる(受容する。runbookの調査手順に記載)。退職者の保存済みbackendトークンは、`account_inactive`が観測されるまでmcp側DBに残る(backendが403を返し続けるので操作はできない。退職処理後にmcp側の該当行を削除する手順をrunbookに暫定で記載。恒久対応は別変更セットB) |

### 5'の宣言(呼ぶbackendルートの実要件。`EnsureRouteFeatureAccess::featureFor`・`routes/api.php`で確認済み)
| ツール | requiredFeatures | requiredPermissions |
|---|---|---|
| get_my_attendance_day / get_my_attendance_month / get_my_monthly_summary / get_my_monthly_attendance_status | attendance.timesheet | attendance.read |
| get_my_attendance_events | attendance.entry | attendance.read |
| clock_in / clock_out / start_break / end_break | attendance.clock | attendance.update |
| create_attendance_day_draft / update_attendance_day_draft / bulk_update_attendance_days / apply_import_to_monthly_draft | attendance.timesheet, attendance.entry | attendance.read, attendance.update |
| delete_attendance_day_draft | attendance.entry | attendance.update |
| submit_monthly_attendance | attendance.timesheet | attendance.update |
| preview_attendance_import | attendance.entry | attendance.read |
| mcp自身のDBのみのツール(下書き取得・一覧・項目確認・検証・取消・取り込みセッション系)、list_approver_candidates、get_my_profile、get_my_overview、get_my_calendar、get_my_work_schedule、get_my_leave_balance・get_my_leave_requests(ツール内の`hasFeature`確認を維持) | なし | なし |

実装時、`get_my_monthly_attendance_status`等の呼び先が上表と異なれば、実際のルートに合わせて表を直し報告する。

### 再発防止の網羅テスト(決定9へ追加)
- backend: `McpContractTest`に、mcpが呼ぶ代表ルートごとの`feature`(`featureFor`)・`permission`ミドルウェア・`ability`を契約フィクスチャ`tool_route_requirements.json`として記録する(`UPDATE_CONTRACTS=1`で生成)。
- mcp: ツール→呼ぶルートの対応表をテストに持ち、各ツールの`requiredFeatures()`・`requiredPermissions()`が、そのルート群の要件の和集合と一致することを、上のフィクスチャで検証する(`ToolScopeCoverageTest`の流儀。ツールを追加して宣言し忘れると失敗する)。
- 追加の受け入れ条件: timesheetのみ/entryのみ/clockのみの利用者で、ツールの出し分けがbackendの403と一致する。`tools/list`で失効しても`revoked`行は1行。ツール実行時に`forbidden`と二重にならない。`backend_path`にID・クエリ・トークンが含まれない(`SecretsNotLoggedTest`に失効経路を追加)。`/access/me`の403での失効、他ルートの403で非失効。タイムアウト文言3種・`REJECTED`に化けない。`BackendLinkChecker`の判定(5xx・タイムアウト・失効しない403で通る、401/`/access/me`の403/`account_inactive`で`invalid_grant`と`oauth/refresh`の`revoked`行)。
- 旧仕様を直す箇所: `TokenLifecycleTest`(14-15・64-80・112-129行付近)、`ApproverSelectionScenarioTest`(107-142行付近。403で失効→失効しないに反転)、`ToolScopeCoverageTest`・`TokenScopesTest`・`LeaveBalanceToolTest`・`LeaveRequestsToolTest`・`GetMyOverviewToolTest`のコメント、`/access/me`のfeaturesが`attendance.clock`・`attendance.entry`だけのフィクスチャ(月次ツールを呼ぶテストには`attendance.timesheet`を足す)、本体コードのdocコメント(`BackendApiClient`・`BackendSession`・`BackendLinkChecker`・`TokenRevoker`・`BackendCheckedRefreshTokenGrant`・`EnsureTokenNotRevoked`・`FlowOfficeTool`・`GetMyLeaveRequestsTool`・`GetMyLeaveBalanceTool`)、`docs/25`(232-234・256-258行)、`mcp/README.md`(47-49・128・213行付近)、`mcp/CLAUDE.md`。

## 3. 対象外(別変更セットの候補。再発防止として提案)
- **A. `resource`(RFC 8707)の宛先検証**: 仕様はトークンの宛先検証をMUSTとするが、現状は照合していない(Passport標準は`resource`を保持しない)。認可時の`resource`保存・照合の設計が要る。末尾スラッシュ違い(`/mcp`と`/mcp/`)の扱いも決める。
- **B. 退職・無効化時のbackend側の連携失効**: ユーザー管理のイベントを購読するReactorで連携を失効する(原則15)。実現すれば決定3の例外が不要になる。
- **C. 承認時の機能検査の精緻化**: `attendance:self:read`の承認時Feature要件(entry)と、月次ツール(timesheet)の差。スコープ単位の承認ではツール単位の要件を表せないため、画面でどう見せるかの仕様判断が要る。
- **D. `/access/me`の`permissions`と各ルートのスコープ別判定のずれ**。
- **E. 再接続時の旧連携の停止**(`replace_integration_id`)。
- **F. 失効(`revoked`)を管理画面・通知で利用者に見せる**。
- DCRのクライアントIDメタデータ文書(CIMD)対応。

## 4. ドキュメントへの影響
- `docs/25-usecases-integrations-mcp.md`: 失効の契機(232行付近。「backendが401/403」→「401、または403かつ`account_inactive`」)、403はツールエラーで失効しない旨、タイムアウト、監査項目。256〜258行の「403で連携を失効させないため」の記述は、機能の事前確認の理由を「呼ぶ前に案内を返すため」に直す。
- `docs/27-release-runbook.md`: 決定8。
- `mcp/README.md`・`mcp/CLAUDE.md`(該当があれば)・`backend`の`EnsureActiveAccount`の説明(あれば)。
- `docs/16`: mcpは独立DBのため対象外(mcp側のテーブル定義が文書にあれば`mcp_audit_logs`へ2列を追記)。

## 5. 受け入れ条件
- [ ] backendが403(`account_inactive`以外)を返しても、Passportトークン・連携行は残り、次のツール呼び出し・リフレッシュが通る。
- [ ] backendが401、または403+`account_inactive`のときは従来どおり失効し、`result='revoked'`の監査行が`backend_status`・`backend_path`付きで残る。
- [ ] 月次読み取りツールは`attendance.timesheet`が無い利用者には一覧に出ない。
- [ ] タイムアウトは新しい文言のツールエラーで、失効しない。
- [ ] backend(`EnsureActiveAccount`の`error_code`のテスト含む)・mcpの全テストが通る。ドキュメントを更新する。
