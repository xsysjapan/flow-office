# MCPの業務シナリオテストと、承認者が分かるMCPツールの設計(TDD)

ステータス: 検討中

## 変更要望(原文)
- 「管理系機能はまだ実装しなくて良いです。運用・品質まわりも対応不要です。」(2026-12-20。直前の機能提案のうち、管理者向けの連携管理・通知・接続診断・本番の自動確認・実クライアント検証・操作ログ閲覧などは本件の対象外。候補として`candidates-20261220-ai-connect.md`に残す)
- 「MCPサーバーを使用したユースケースのテストについて、できる限り業務に即したシナリオテストを実施するようにしてください。出来れば高速に回せるレイヤーである程度信頼性のあるテストをお願いします。」
- 「また、設計の話ですが、例えば、TDDなどで承認のワークフローで誰を承認者にするかがわかるようなMCPの設計も検討してください。」

## 現状(As-Is。調査結果。独立レビューで追加・訂正)
- mcp/のテスト(73件)は`Http::fake`でbackendを偽装(`FakesBackend`trait。ただし既存テストは直書きの`Http::fake`)。偽のbackend応答・リクエストは**手書き**で、backendのAPIが変わっても通り続ける。
- **実在の不具合(契約のずれ。本件で最初に直す)**: (1)backendの承認者IDは**UUID文字列**(`AttendanceController::submitMonth`: `approver_user_id`=`nullable|string|exists:users,id`)だが、MCPの`submit_monthly_attendance`は`approver_user_id`を**整数・必須**で受け、既存テストも`42`・`7`で偽装している。**実backendでは提出が成立しない**。(2)承認不要設定の月はbackendでは承認者nullableだが、MCPは必須のまま。
- **承認者を調べるMCPツールが無い**。backendの候補検索`GET /api/users/search`(`approval.execute`の保持者。docs/10)はあるが、`ability:`が付いておらず、`EnsureFullAccessOrExplicitAbility`により、スコープ限定のMCPトークンからは**403**になる(新スコープと同意画面・docs/25・docs/16の反映が必要)。応答`UserSearchResource`は`id,name,email,department,job_title`を返す。
- 承認要否の判定は提出Handler内のみで、判定用の読み取りAPIは無い。
- 休暇・経費などの申請系ツール、承認者視点のツールはMCPに無い。backendには承認者・提出のテストが既に多数あり、層Aで業務ルールを重複して網羅する必要はない。

## 方針(提案)
### 論点0: 先に直す契約のずれ(TDD。層Bの赤から始める)
`submit_monthly_attendance`の`approver_user_id`を文字列(UUID)・任意(承認不要の月は不要)に直し、既存テストの偽装も実形式(UUID)に直す。
### 論点1: テストの層(速さと信頼性の両立。どちらもSQLite in-memory・実HTTPなし)
- **層A: backendの「MCP経路の契約」テスト**(`backend/tests/Feature/McpContract/`): MCPが呼ぶbackend APIの**リクエスト例と実応答**を記録して契約フィクスチャと照合する。業務ルールの網羅は既存のbackendテスト(`domain-test`)に委ね、層Aは「MCPが依存するAPIの形のスナップショット」と、MCP台本に必要な前提データ(承認者・権限・締め)の準備に限る。
  - フィクスチャは**backend側**(`backend/tests/Contracts/mcp/*.json`)に置き、mcpがそれを読む(backendテストはmcp/へ書かない。デプロイ分離を保つ)。ID・日時は正規化(プレースホルダ化)して安定化する。
  - テスト実行時は**照合のみ**(書き込まない)。更新は`UPDATE_CONTRACTS=1`の明示実行でローカル再生成→差分をレビューしてコミット。
  - リクエスト側も契約に含め、層Bで`Http::assertSent`と照合する(mcpが送る形のずれ=論点0のUUID問題を検出するため)。
- **層B: mcpの業務シナリオテスト**(`mcp/tests/Scenario/`): `FakesBackend`にフィクスチャ読み込みを足し、`tools/list`→`search_tools`→`execute_tools`で、AIが辿る流れ(選択順・引数・エラー時のやり直し)を検証。既存の直書き`Http::fake`のテストも移行する。
- 実backendをmcpのテストに載せる案・E2E追加は採らない。
- CI: backendジョブは照合(最新でなければ失敗)、mcpジョブはフィクスチャを読む。両ジョブとも書き込みモードを使わない。
### 論点2: 業務シナリオ(台本)
1.日常の打刻(出勤→休憩→退勤、二重打刻、日またぎ) 2.月末の提出(確認→補正→検証→承認者を探して選ぶ→提出。承認操作と締め後の編集拒否はbackend側で確認) 3.作業報告書から月次下書き(既存`MonthlyAttendanceDraftFlowTest`を台本化) 4.承認者選びの難所(同姓の候補→利用者に確認、権限のない社員の指定→422でやり直し、承認不要の月は承認者なしで提出、差戻し後の再提出) 5.権限の違い(読み取りのみ連携の更新系拒否、停止後は呼べない) 6.提出の取消と再提出(既存`cancel_monthly_attendance_submission`)。
各ケースの応答は、フィクスチャ名で列挙する(実装時にspecへ表で追記)。
### 論点3: 承認者が分かるMCPツール(TDD)
- 新ツール`list_approver_candidates`(読み取り専用。既存の`get_my_*`・`list_my_*`に合わせた名前。遅延ロード側に登録し、`tools-list-full.json`・`LazyLoadingTest`を更新): 引数`query`(氏名・所属の一部。必須。全件返却を避ける)。戻り値は`candidates`(`id`(UUID)・`name`・`department`・`job_title`のみ。**emailは返さない**)と、本人IDと一致する候補への`is_self`フラグ。自己承認の可否・承認要否はbackendの判定なので、ツールは断定せず、提出の結果に従う。
- 検索は`name`・`email`に部分一致するため、emailでヒットした候補は氏名だけが表示されて混乱し得る。mcp側で氏名・所属に一致する候補だけに絞るか、backend側`q`の挙動を確認して決める(実装時に調査)。
- `submit_monthly_attendance`: スキーマを文字列(UUID)・任意にし、説明文に「承認者のIDを推測しない。`list_approver_candidates`で調べ、候補が複数なら利用者に確認する」と明記。backendの422メッセージはそのまま`ToolFailure`で返し、「候補から選び直す」案内を添える(既存の仕組みに沿う)。
- 新スコープ(例`approver:search`)を追加し、backendの`/users/search`へ`ability:`を付ける。同意画面(項目名・グループ)・docs/25・docs/16・`McpLinkScopePolicy`に反映する。読み取り専用の項目として「すべて選択」に含める。
- **承認要否の判定APIは新設しない**(提出の422に任せる)。
- 承認者視点のツール、「いつもの承認者」の並べ替えは作らない。
- **TDDの進め方**: (1)層Bの台本(論点0・論点2の2・4)を先に書いて赤 → (2)層Aでbackendの契約(承認者候補・422の形・リクエストの形)をフィクスチャ化 → (3)ツールとスキーマ修正を実装して緑 → (4)台本を足してリファクタ。
### 論点4: 原則との整合
承認要否・承認権限の判定はbackendのみ(原則9・11)。ツールは候補を提示するだけで承認者を決めない(原則5。申請者が都度指定)。新たなCommandは作らず(候補検索は読み取り。原則17)、スコープはbackendのAPI権限の仕組みに沿う。
### 論点5: 対象外
管理者向けの連携管理・通知・接続診断・本番の動作確認の自動化・実クライアント検証・操作ログ閲覧、承認者視点のMCPツール、休暇・経費など他の申請系ツール、E2E追加、承認要否判定APIの新設。

## 受け入れ条件(案)
- 層Bの台本(論点0・2)が全て緑。`submit_monthly_attendance`が実形式(UUID・任意)で`Http::assertSent`と契約フィクスチャに一致する。
- 手順の確認: `UserSearchResource`に項目を1つ足すと層Aが赤になり、`UPDATE_CONTRACTS=1`で再生成→差分レビュー→緑に戻せる。CIは照合のみで、未更新だと失敗する。
- 承認者の台本で、`submit`の`approver_user_id`が直前の`list_approver_candidates`の戻りのIDと一致する(推測していない)ことをアサーションする。権限のない社員の指定は422からのやり直しになる。
- 実行時間(ローカル、`php artisan test --parallel`の層A・層B対象のみ)を実装結果に記録し、層Aは既存backend全件に+1分以内、層Bは30秒以内を目安にする(超過時は理由を記録)。
- `tools/list`の直接公開ツール数・サイズが既存の上限を超えない。新ツールは遅延ロード側。

## ドキュメントへの影響
docs/25(ツール一覧・承認者の決め方・新スコープ)、docs/16(integration_scopes)、docs/10、mcp/README.md・mcp/CLAUDE.md(テストの層・フィクスチャの更新手順)、`.claude/skills/domain-test`(MCP経路の契約テストの新章)。

## ユーザー確認事項
1. 論点0は実在の不具合(承認者IDの型の不一致)なので、本件で最初に直す。この扱いでよいか。
2. 新スコープ`approver:search`を追加し、`/users/search`にability付与+同意画面に項目追加してよいか(承認者候補検索はAI連携の「閲覧」系の許可として扱う案)。
3. 候補に返す情報を氏名・所属・役職(emailなし)とする案でよいか。
4. 契約フィクスチャをbackend側に置き、mcpがそれを読む向き(照合のみ・更新は明示実行)でよいか。
