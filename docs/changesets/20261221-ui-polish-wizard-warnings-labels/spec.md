# AI連携ウィザードの手順整理・月次勤怠の代休警告の表示・スコープ表示名の統一・実画面確認

- 日付: 2026-12-21
- ステータス: 実装中(ユーザー確認済み 2026-12-21: 要望と各解釈=ウィザードは「手順の最初のステップ」、警告は「月次勤怠の代休警告」)
- 要望(ユーザー 2026-12-21): (1)「実画面の確認」(2)「警告表示」(3)「ラベル修正」(4)ウィザードの最初にURLが出るのは意味がないのでやめる。DCR設定・Museでの動作確認は済み。

## 1. 決定
### 1.1 ウィザード(AI連携)
- 管理者向け(Claude・ChatGPT)と社員向け(Muse)のウィザードの**1手目「接続用URLをコピー」を削除**する。URLは、実際に入力する手順(Claude「コネクターを追加する」・ChatGPT「MCPサーバーを追加する」・Museの「依頼する」)の中で、コピーボタン付きで初めて出す(Museの依頼文には既にURLを含むので、Museは独立のURL手順を無くすだけ)。
- ページ上部の「接続用URL」カードは残す(今回の対象外)。手順の番号・「次へ」「戻る」の動きは手順数の増減に追従する。`aiConnectGuides.ts`の手順を変える際、`aiConnectGuides.test.ts`・`AiConnectSetupPage.test.tsx`・`MyIntegrationsPage.test.tsx`・storiesの期待を更新する。

### 1.2 月次勤怠の代休警告の表示
- backendの`AttendanceMonthResource.compensatory_leave_warnings`(string[]。休日出勤の実績が取り消されたが既に代休を使用している場合の整合性警告)を、`legal_holiday_warnings`を表示している箇所(月次勤怠詳細・月次勤怠一覧・参照ページ)と**同じ部品・同じ見た目**(Badge tone=warning+文言)で表示する。型(`AttendanceMonth`)に`compensatory_leave_warnings: string[]`を追加。警告があっても承認・提出は止めない(表示のみ)。文言はbackendの文字列をそのまま出す。
- (参考)代休の未充当の警告は代休画面で表示済み。

### 1.3 スコープ表示名の統一
- 現状、同じスコープの表示名がbackend(`McpLinkScopePolicy::LABELS`)・mcp(`config/mcp.php`)・frontend(`integrationScopes.ts`)でばらばら。**frontendの動詞形に統一**し、3か所を同じ文字列にする(下表が正)。
- 統一表:
  | スコープ | 表示名 |
  |---|---|
  | `profile:self:read` | 自分のプロフィールを閲覧する(必須・外せません は別表示) |
  | `attendance:self:read` | 自分の勤怠を閲覧する |
  | `attendance:self:clock` | 自分の打刻を行う |
  | `attendance:self:draft` | 自分の月次勤怠下書きを作成・編集する |
  | `attendance:self:update` | 自分の日次勤怠を編集する |
  | `attendance:self:validate` | 自分の月次勤怠下書きを検証する |
  | `attendance:self:submit` | 自分の月次勤怠を提出する |
  | `leave:self:read` | 自分の休暇(有給・特別休暇・代休)を閲覧する |
  | `leave:self:create` | 自分の有給・特別休暇を申請する |
  | `schedule:self:read` | 自分の勤務予定を閲覧する |
  | `approver:search` | 承認者候補(氏名・所属)を検索する |
  | `report:self:import` | 作業報告書を取り込む |
  | `notifications:self:read` | 自分の通知を閲覧する |
  | `tasks:self:read` | 自分の申請・タスクを閲覧する |
- backendのLABELSの「(常に許可)」等の付記は表示名とは別の属性(`required`)で表すので、表示名からは外す。テスト: backendのLABELS・mcp `config('mcp.scopes')`・frontend `SELECTABLE_SCOPES`(+profile)が上表と**完全一致**することを固定する(backendのUnitテストで、mcp configとfrontendの`integrationScopes.ts`をファイルとして読んで突き合わせる)。既存の表示名をアサートしているテストを更新する(grepで洗い出す)。
- `leave:self:read`は段階1で代休・振替休日も含むようになったため、表示名に「代休」を入れる。

### 1.4 実画面の確認
- 実API(backend+DB+シード)につないだ画面で、次を開き、スクリーンショットで確認する: 代休画面(仮付与・未充当・申請後の警告)、月次勤怠(代休警告)、AI連携設定とウィザード(URL手順の削除)、API・MCP連携の許可範囲変更ダイアログ(新ラベル)。不具合があれば報告して直す(1.1〜1.3の範囲外の不具合は一覧にして報告)。

## 2. 対象外
- ページ上部の「接続用URL」カード、月ブロックのクエリ数の削減、代休の月次勤怠警告の文言変更。

## 3. 受け入れ条件
- [ ] ウィザードの各サービスの1手目がURLコピーではなくなり、URLは入力手順の中でコピー付きで出る。
- [ ] 月次勤怠の詳細・一覧・参照で`compensatory_leave_warnings`が`legal_holiday_warnings`と同じ見た目で出る(警告なしなら出ない)。
- [ ] 3か所のスコープ表示名が統一表と一致し、テストで固定されている。
- [ ] 実画面のスクリーンショットで上記が確認でき、結果を報告する。
- [ ] backend・mcp・frontendの全件テスト・tsc・oxlintが通る。

## 4. ドキュメントへの影響
docs/25・mcp/README.md(スコープ表示名)、AI連携の手順を書いた箇所(あれば)。
