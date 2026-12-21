# 自分の情報の総合API(`GET /me/overview`)と、全休暇種別のMCP対応

- 日付: 2026-12-21
- ステータス: 検討中
- 要望(ユーザー 2026-12-21): (1) 直近の通知・勤務状況・今月の残業時間・有給残数・自分のタスクなどを**1つのエンドポイント**で提供できるか。(2) 「有給だけでなく特別休暇など、深く確認してください」。(3) 「事前にReadModel化できるかも検討」→ 検討の結果、**「各文脈の読み取りサービスを呼んで合成する方式」**で進める(ユーザー確認 2026-12-21「そうすると前者になりますね」)。
- 前提: `20261221-mcp-leave-balance-tool`(有給の残日数のみ。`GET /paid-leave/balance/mine`)は実装済みで先にコミットする。本変更はその拡張。

## 調査結果(事実。根拠はinvestigator報告)
- 限定トークン(`leave:self:read`等)は、`ability:`の付いたルート以外は**全て403**(`EnsureFullAccessOrExplicitAbility`)。
- 有給の残数・付与・申請・履歴は`ability:leave:self:read`付きで限定トークンから読める。
- **特別休暇**(`/special-leave/types`・`grants/mine`・`requests/mine`・`history/mine`)・**代休**(`/compensatory-leave/grants/mine`・`requests/mine`・`history/mine`)・**振替休日**(`/shift-swap/requests/mine`)の本人向けGETは`ability:`が**無く**、限定トークン(MCP連携)からは403(=MCPが使うと連携が失効する)。残数の合計を返すAPIも無い。
- `leave:self:read`の対象は、スコープ名・ラベル(「自分の休暇・有給の参照」)上は休暇全般だが、実際に通るのは有給だけ。`get_my_leave_requests`も有給のみ。
- 時間単位年休の専用APIは見当たらない(残数は日数のみ。要確認)。

## 決定
### 決定1: 方式は「読み取りサービスの合成」(ReadModel化しない)
- `GET /me/overview`は、各文脈が公開する**読み取りサービス(Query)**を呼んで合成する。他の文脈のテーブルを直接読まない(原則15)。overview専用のReadModel(イベントから作る非正規化テーブル)は作らない。
- 理由: (a) 値の多くが**時間依存**(今日の勤務状況、有給の有効期限の判定、月の切り替わり、「直近」)で、イベントだけでは決まらず読む時点の計算が要る。 (b) 各ブロックは既存ReadModel(attendance_days・paid_leave_grants・notifications・workflow_requests等)をすでに読んでおり、overviewのための二重の投影は再生成保証・保守のコストだけ増える。 (c) 表示頻度に対し1リクエスト数クエリで足りる想定。性能が問題になったら、**ブロック単位で**ReadModel化を検討する(対象外)。
- 各ブロックの計算は、既存の集計ロジックを呼ぶだけ。overview側で業務計算をしない(原則11)。

### 決定2: ブロックと必要なスコープ(限定トークンは許可のあるブロックだけ返す。他は省く)
| ブロック | 内容 | 限定トークンのスコープ |
|---|---|---|
| `profile` | 氏名・所属 | `profile:self:read`(必須) |
| `today` | 今日の勤務状況(出勤中/休憩中/退勤済/未出勤)・今日の予定 | `attendance:self:read` |
| `month` | 今月の残業時間・勤務日数・確定状況 | `attendance:self:read` |
| `leave` | 休暇種別ごとの残数(決定3) | `leave:self:read` |
| `notifications` | 直近の通知(件数上限10・未確認数) | 新設`notifications:self:read` |
| `tasks` | 承認待ち件数・自分の申請の状況・自分に割り当てられたバックオフィスのタスク件数 | 新設`tasks:self:read` |
- 通常ログイン(`*`)は全ブロック。`?include=today,month,...`で絞れる(省略は許可のある全ブロック)。許可の無いブロックは**403にせず省く**(`blocks_unavailable`に理由付きで列挙。限定トークンで連携が失効しないため)。
- 新スコープ`notifications:self:read`・`tasks:self:read`をカタログ・`McpLinkScopePolicy`(読み取り=更新系でない)・frontendの選択肢・docsに追加する(許可画面・許可範囲の変更画面にも自動で出る)。**ユーザー確認事項(下記)**。

### 決定3: 休暇は全種別を返す(有給・特別休暇・代休・振替休日)
- backendに`GET /leave/balance/mine`(`ability:leave:self:read`)を新設し、`{data:{paid:{total_remaining_days, grants[]}, special:[{type_name, total_remaining_days, grants[]}…], compensatory:{total_remaining_days, total_remaining_minutes, grants[]}}}`を返す(種別ごとに各文脈の読み取りサービスから合成。合計はbackendで計算)。振替休日は残数の概念が無いので残数には含めず、申請(決定4)のみ。`GET /paid-leave/balance/mine`は今回のこのAPIに**置き換えて削除**(未リリースのため互換は残さない)。`/me/overview`の`leave`ブロックはこのサービスを呼ぶ。
- 時間単位年休: 現状の残数モデルに載っていないことを実装前に確認し、無い場合は`leave`ブロックに含めず注記(対象外)。

### 決定4: 休暇系の本人向けGETに`ability:leave:self:read`を付ける
- 特別休暇(`types`・`grants/mine`・`requests/mine`・`history/mine`)・代休(`grants/mine`・`requests/mine`・`history/mine`)・振替休日(`requests/mine`・`requests/{id}`)の**本人向けGET**に`ability:leave:self:read`を付ける(permission等の既存の制限は維持。本人限定のままなので越権は起きない)。取消(`/cancel`)等の書き込み系は今回は変えない。
- MCPの`get_my_leave_requests`に`kind`(`paid`既定/`special`/`compensatory`/`shift_swap`)を追加し、種別ごとの本人向け一覧を返す。`get_my_leave_balance`は決定3の新APIを呼ぶ(全種別)。

### 決定5: MCPツール
- `get_my_overview`(新・遅延ロード側。説明に「今の自分の状況・今月の残業・休暇残数・通知・タスクをまとめて取得」)。`include`引数。必要スコープは`profile:self:read`のみ(許可のあるブロックだけ返る)。ツール単体では403にならない設計のため`ToolScopeCoverageTest`には「ability不問の合成API」として表に追加する。
- 失効防止: ブロックごとの許可判定はbackendの`/me/overview`内で行い、許可の無いブロックは省略する(403を返さない)。

## テスト
- backend: 各ブロックの正常・限定トークンでの省略(`blocks_unavailable`)・`include`・他人の情報が混ざらない・`/me/overview`が他の文脈のテーブルを直接読まない(アーキテクチャテスト=Queryサービス経由)・特別休暇/代休の合計・振替休日が残数に含まれない・新ability付与(限定トークンで200・abilityの無いトークンは403)・新スコープの検証(許可画面・範囲変更)。シナリオ: 休日出勤→代休付与→申請→残数の変化が`/leave/balance/mine`と`/me/overview`に出る。
- mcp: `get_my_overview`・`get_my_leave_balance`(全種別)・`get_my_leave_requests`の`kind`、契約フィクスチャ、`ToolScopeCoverageTest`、`LazyLoadingTest`、検索でのヒット。
- frontend: 新スコープの選択肢・文言(許可画面・範囲変更ダイアログ)。画面のホームは今回は変えない(対象外)。

## 対象外
- overview専用ReadModel(性能問題が出たらブロック単位で検討)、画面ホームのoverview化、時間単位年休(未対応の場合)、休暇の取消・申請系のMCP化、`/paid-leave/balance/mine`の互換維持。

## ユーザー確認事項
1. 通知・タスクのために新スコープ`notifications:self:read`・`tasks:self:read`を追加してよいか(既存の連携に自動では付かない=許可範囲の変更画面で付与)。
2. ブロックは上の6つで足りるか。

## ドキュメントへの影響
- docs/25(UC・ツール表・スコープ)、docs/09・docs/12(休暇)・docs/16(なし)・docs/17(なし)・docs/04(読み取りサービスの境界)、mcp/README.md、OpenAPI。
