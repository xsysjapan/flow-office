# AI連携の登録・利用フローのUI改善(「API・MCP連携」画面の再設計)

ステータス: 完了

## 変更要望(原文)
- 「AIのプラグイン登録のフローも改善するようにようけんをまとめたつもりですが、UIが以前のまま変わっていません。なぜ変わっていないのでしょうか。機能を追加したり、改修する際に使いやすいuiを検討するようにしてください。それ以外に改善点がないかも考えてください」(2026-12-20)

## 変更されなかった理由(原因分析。独立レビューで訂正)
- 前回の変更セットのモック(`20261220-ai-connector-mcp/assets/usage-and-screen-flow.md`)には、一覧の見出し「AI連携」と列(連携先・許可日時・最終利用・状態・停止)まで**描いてあった**。しかし実装は既存の「API・MCP連携」画面(見出し・列・「⋯」メニュー)のまま、種別表示と「すべて選択」を足しただけで、**モック通りに作られず、実装後に画面を開いて確認もしていなかった**。
- 接続用URL・Client ID・サービス別手順は、画面に出す設計自体をしておらず、docs/25にだけある。
- プロセス面: 変更セットに「利用者の操作フローとUI」の検討項目が無く、モックと実装の突合も受け入れ条件に無かった(`.claude/skills/changeset`に項目を追加済み。モックとの差の確認も含む)。

## 現状(As-Is)
- 「API・MCP連携」(`MyIntegrationsPage`): 「新規登録」ボタン→手動登録フォーム(種別・名称・用途・スコープ)が最初に開く導線。一覧は種別・状態・スコープ・停止/再発行。
- AI連携の始め方の案内・接続用URLの表示・コピー・サービス別の手順・接続状況は画面に無い(docsのみ)。
- 許可画面`/mcp-link`は新設済みで、接続元ホスト・検証済み/未検証バッジ・未検証時の注意・更新系の無効化・「すべて選択」は**実装済み**(`McpLinkPage.tsx`)。未実装は許可項目のグループ化と文言の統一のみ。
- 利用者の違い(docs/25:218-229): Claude・ChatGPTは**管理者**が組織にコネクターを登録し(接続用URL・必要ならClient ID・コールバックURI)、社員はAI側の「Connect」を押すだけ。Museは社員が各自登録する。`/integrations`は全社員向け(show条件なし)。
- 管理者向けの画面は無い(事前登録クライアントは`php artisan mcp:register-client`、全停止は`integrations:revoke-all-mcp`のCLIのみ)。

## 仕様確定事項(2026-12-20 ユーザー回答を反映。実装前にレビューを受ける)
ユーザーの決定: (1)画面は管理者向けと社員向けで分ける。(2)接続用URL・Client IDなどは管理画面と社員向け画面で分けて出す。(3)「登録方法の入り口を選択させて、適切な開通ウィザードを表示する」。(4)追加機能は入れず、**今後同様の抜けを減らすためのスキル・ガイドラインの修正**を本件に含める。

### 論点1: 画面の構成(決定)
- 社員向け「API・MCP連携」(`/integrations`。画面名・メニュー名は従来のまま。ユーザー指示(2026-12-20): AIだけでなくAPI利用もセルフサービスで許すため名称・機能を残す): 上段に**「連携を始める」入口**(登録方法の選択)、下段に「連携中のアプリ」一覧(行内に停止)。「個人アプリ・トークン」も入口の1つ(下記)。
- 管理者向け「AI連携の設定」(管理画面。権限はFeature・Permissionで制御): Claude・ChatGPTのコネクター登録に使う情報(接続用URL・コールバックURI・必要ならClient ID)と、組織への登録手順のウィザード。
### 論点2: 入口とウィザード(決定)
- 入口は選択式(カード/ラジオ): ①Claude ②ChatGPT ③Muse ④自分で作ったアプリ・個人トークン。選ぶと対応する**ステップ式ウィザード**を表示する(1画面1ステップ、戻る/次へ、最後に完了確認)。
- ①②(社員): 「あなたの会社ではすでに管理者がコネクターを登録済みか」を最初のステップで案内し、AI側で「Connect」を押す→会社アカウントでログイン→許可画面→完了、の順を表示。未登録なら管理者向けの設定を依頼する案内(管理者へのリンク/連絡の文言)。
- ①②(管理者向け画面): コネクター登録のウィザード(接続用URLをコピー→AI側の管理画面へ貼る→コールバックURI・Client IDの入力→テスト接続)。
- ③Muse: 社員が各自登録するため、社員向けウィザードに接続用URLのコピーと手順を含める。
- ④個人トークン: 既存の登録フォーム(種別・名称・用途・スコープ)をウィザード化(インラインの折りたたみではなく別ステップ/Dialog。docs/18の方針に合わせる)。発行したトークンは一度だけ表示。再発行・停止は一覧から従来どおり。
- 手順の文言の正はdocs/25の1か所とし、画面はそこから転記する(各社画面の名称は未検証である旨を画面にも注記)。
### 論点3: 接続情報の出所(決定+未決の細部)
- 接続用URL: frontendが`<origin><VITE_BASE_PATH>mcp`から組み立てコピーボタンを付ける(API不要)。
- Client ID: 正はmcp/のDB。管理者向け画面には「`php artisan mcp:register-client`の出力を入力する欄/案内」を置くのみとし、実在するClient IDの一覧取得はmcp側の管理APIが要るため**別の変更セット(候補)**とする。(レビューでの確認事項)
### 論点4: 一覧・許可画面
- 一覧は既存列に「接続日・連携先名」を足して行内で停止できるようにする範囲に限定(許可画面のグループ化・再接続の自動停止・管理画面の拡張などは候補として記録し、本件に含めない)。
### 論点5: 今後同様の抜けを減らすスキル・ガイドライン修正(本件に含める)
1. `.claude/skills/changeset`: 「利用者の操作フローとUI」項目(追加済み)に、利用者の種類(管理者/社員)ごとの入口の洗い出しと、モックと実装の突合を受け入れ条件に必須化することを追記。
2. `.claude/skills/ui-interaction-patterns`: 「登録・接続・設定の手順を伴う機能」は、入口の選択とステップ式ウィザードを使うパターン、手順の文言の正を1か所に置く規則、既存画面の改名時の影響範囲の洗い出し(pageHierarchy・routeManifest・テスト・docs)を追記。
3. `.claude/skills/delegate-implementer`: 画面を作る委譲では、変更セットのモックを指示に添付し、実装後にモックとの差を報告させ(ブラウザ/スクリーンショットで確認)、完了レビューでも画面を開いて確認することを追記。
4. `CLAUDE.md`(ルート): 委譲レビューの項に「画面の変更は完了レビューで画面を実際に確認する」を1行追記。
### 候補として記録(本件に含めない)
管理者向けのクライアント管理・監査ログ閲覧・全停止、メール通知、動作確認ボタン、有効期限の表示、再接続時の自動停止、許可画面のグループ化、実クライアントでの接続検証、接続通知(許可後はAIサービスへ遷移するためflow-officeへ戻らない)。`docs/changesets/candidates-20261220-ai-connect.md`に記録。

## 受け入れ条件(案)
- 社員が「API・MCP連携」画面で入口を選ぶと、対応するウィザードが表示され、手順どおり進められる。連携中の一覧から行内で停止できる。
- 管理者が「AI連携の設定」で接続用URL・コールバックURIをコピーし、組織への登録手順を最後まで進められる。権限の無い利用者には出ない。
- 個人トークンの登録・再発行・停止は従来機能を維持したままウィザード化される。
- **実装後に画面を開いて確認し(スクリーンショット)、モック(`assets/ai-connect-screens.md`)との差を実装結果に記載する。**
- スキル・ガイドライン(論点5の1〜4)が更新されている。

## ドキュメントへの影響
docs/25(画面名・フロー・手順の正)、docs/18(メニュー名)、`.claude/skills/`(論点5)、ルートCLAUDE.md、frontendの画面名の参照箇所(pageHierarchy・routeManifest・McpLinkPage文言・テスト・stories)。backendのOpenAPIタグは変更しない。

## レビュー履歴
- 2026-12-20 独立レビュー(general-purpose)1回: 10件。重大2(登録入口の利用者の取り違え=管理者/社員、接続用URL・Client IDの出所)、重要3(原因分析の事実誤認、メニュー名変更の影響範囲、接続通知の発火条件が未定義)、中4(論点5の候補のリスク、モック不整合、UI規約との整合、受け入れ条件の漏れ)、軽1。**論点1・2・5はユーザー確認後に作り直す**(下記「ユーザー確認事項」)。

## 仕様確定事項(実装用。2026-12-20 ユーザー指示「実装に進んでください」。「ファジーにしない」「問題が出たら過去の要件で確定、できなければ質問」)
実装前の確認事項(権限・メニュー・文言)は次のとおり確定する。
1. **共通部品**(`add-frontend-component`スキルに従い、component+story+testの3点):
   - `components/StepWizard/StepWizard.tsx`: props `steps: { title: string; content: ReactNode }[]`、`onFinish: () => void`、任意`finishLabel`(既定「閉じる」)、`canProceed?: (stepIndex: number) => boolean`(既定は常にtrue)、`onBeforeNext?: (stepIndex) => Promise<boolean> | boolean`(最終の前のステップで「発行」等の副作用が要るときに使う。falseなら進まない)。見出し「ステップ n/N: <title>」、進行表示(`<ol>`、現在は`aria-current="step"`)、「戻る」(1ステップ目はdisabled)・「次へ」(最終ステップでは`finishLabel`のボタンに変わり`onFinish`)。`Button`・既存の`ui-design-system`のトークンのみ使う。
   - `components/CopyableValue/CopyableValue.tsx`: props `value: string`、`label: string`(aria-labelにも使う)、`multiline?: boolean`。値をmonospaceで表示し「コピー」ボタンで`navigator.clipboard.writeText`、成功後2秒間「コピーしました」を表示(`aria-live="polite"`)。clipboardが使えないときは値を選択状態にしてメッセージ「コピーできませんでした。値を選択してコピーしてください」を出す。
   - `lib/mcpEndpoint.ts`: `getMcpEndpointUrl(origin = window.location.origin, baseUrl = import.meta.env.BASE_URL): string` = origin(末尾スラッシュなし)+ baseUrl(前後のスラッシュを1つに正規化)+ `mcp`(例: `https://example.com` + `/flow-office/` → `https://example.com/flow-office/mcp`。baseUrlが`/`なら`https://example.com/mcp`)。単体テストで3パターン。
2. **手順の文言**: `pages/integrations/aiConnectGuides.ts`に定数(型付き)で持つ。正は`docs/25-usecases-integrations-mcp.md`「接続手順」(同ファイル冒頭コメントに明記)。社員向け・管理者向けのステップ配列を関数`getEmployeeGuide`・`getAdminGuide`として、サービス別(`claude`・`chatgpt`・`muse`)に定義。各ガイドの先頭に注記「画面名・ボタン名は各社の更新で異なる場合があります(実機未確認)」を表示。
3. **社員向け「API・MCP連携」(`/integrations`。`MyIntegrationsPage`を改修。ファイル名はそのまま)**:
   - 見出し「API・MCP連携」(Cardのtitle)。上段「連携を始める」セクション「連携を始める」: ラジオ(`RadioGroup`)4択 =「Claude」「ChatGPT」「Muse(実験的)」「自分で作ったアプリ・個人トークン」、ボタン「次へ」(未選択はdisabled)→選択に応じた`Dialog`内の`StepWizard`を開く。インラインの「新規登録」フォームとボタンは廃止し、個人トークンはこのDialogのウィザードに移す。
   - Claude・ChatGPT(社員、3ステップ): 1「会社でコネクターが登録済みか確認」(管理者が登録済みならそのまま次へ。未登録なら管理者に「AI連携の設定」での登録を依頼する旨。管理者の場合のみ`/admin/ai-connect`へのリンクを表示=`effective_permissions`に`system_settings.read`があるとき)、2「<サービス>で接続する」(docs/25の社員の手順)、3「許可して完了」(flow-officeの許可画面で内容を確認して「許可する」。完了後は一覧に表示される)。
   - Muse(3ステップ): 1「接続用URLをコピー」(`CopyableValue`で`getMcpEndpointUrl()`)、2「Museに依頼する」(docs/25の依頼文テンプレートをURL差し込みで`CopyableValue multiline`表示)、3「許可して完了」。
   - 個人トークン(3ステップ): 1「種別・名称・用途」(既存フォームの種別(`mcp_client`を除く)・名称・用途。名称は必須)、2「許可する操作」(既存のスコープ選択+「すべて選択」)、3「確認して発行」(入力内容の確認表示。「発行」ボタン=`onBeforeNext`で既存の登録mutationを呼び、成功したらトークンを`CopyableValue`で一度だけ表示し、「閉じる」で終了。失敗(422等)時は既存と同じエラー表示を該当ステップのフォーム項目に出して進まない)。発行したトークンは従来どおり閉じると二度と表示しない(警告文あり)。
   - 下段カード「連携中のAIアプリ」: 既存の一覧(名称・種別・許可された操作・状態・最終利用・「⋯」メニュー)に**列「接続日」(`created_at`)を追加**。空の状態は`EmptyState`「まだ連携していません。上の「連携を始める」から始めてください」。再発行・停止の操作(「⋯」メニュー+確認ダイアログ)は現状のまま変えない。
   - 画面名・メニュー・パンくず: `routeManifest.ts`のlabel、`pageHierarchy.ts`のtitle、画面名は**変更しない**(「API・MCP連携」のまま)。管理者向けのみ新規に「AI連携の設定」を追加。
4. **管理者向け「AI連携の設定」(`/admin/ai-connect`。新規ページ`pages/admin/AiConnectSetupPage.tsx`)**:
   - 管理メニュー(`adminNavGroups.ts`)のシステム設定グループに追加: label「AI連携の設定」、description「AIアプリ(Claude・ChatGPT・Muse)への接続用情報と登録手順を確認する」、feature`administration.settings`、permission`system_settings.read`。`App.tsx`のAdminLayout配下にルート、title「AI連携の設定」(親は既存規約どおり管理メニューから自動登録=null)。表示のみ(設定の保存・APIはなし)。
   - 画面: 接続用URL(`CopyableValue`)と、ラジオ3択(Claude/ChatGPT/Muse)+「次へ」で管理者向けウィザード(Dialog内`StepWizard`)。Claude(4ステップ): 1接続用URLのコピー、2「Organization settings → Connectors → Add → Custom → Web」でURLと名称(`flow-office`)を設定、3「Sign-in method=OAuth、Your own OAuth client にClient IDを入力」(Client IDは運用担当者が`php artisan mcp:register-client`で発行した値。docs/27参照。画面に値は出さない)+redirect URI`https://claude.ai/api/mcp/auth_callback`(`CopyableValue`。運用担当者が事前登録クライアントに登録する値)、4完了(社員は「API・MCP連携」画面から接続できる旨)。ChatGPT(4ステップ): 1URLコピー、2「Plugins → Add custom MCP server」で名称・MCP URL・認証=OAuth、3画面に表示されるOAuthコールバックURIを運用担当者に伝えて事前登録クライアントのredirect URIに追加してもらう、4テスト接続でツールを確認してワークスペース内に公開(ツール変更時は再スキャン・承認・再公開)。Muse(2ステップ): 1「Museは管理者の組織登録が不要。社員が各自登録する」旨と、2社員向け「API・MCP連携」画面への案内(ページ下部に`/integrations`への常設リンク)。
5. **権限・Feature**: 管理者ページは`effective_permissions`に`system_settings.read`が無い利用者には既存の`PermissionDenied`表示(他の管理ページと同じ)。メニューは`adminNavGroups`の既存の判定に従う。
6. **テスト**: StepWizard・CopyableValue・mcpEndpoint・`aiConnectGuides`(各ガイドのステップ数が上記どおり、先頭に注記があること)・社員向けページ(入口の選択→ウィザード→個人トークン発行の成功・422エラー・「すべて選択」、Claude/Chatgpt/Museの各ウィザードの表示、空の状態、接続日列、管理者にだけ`/admin/ai-connect`リンク)・管理者ページ(権限なしで拒否、各サービスのウィザードのステップ数、URLのコピーボタン)をVitestで。既存の`MyIntegrationsPage.test.tsx`・`McpLinkPage.test.tsx`・`AdminLayout.test.tsx`・`pageHierarchy`関連テストの期待値を新しい仕様に合わせて更新する(削除・弱める変更はしない)。storyは新規コンポーネント・ページに付ける。E2Eは追加しない(既存のe2eで`integrations`を参照するspecが無いことを確認)。
7. **実装後の確認**: ブラウザ(Storybookまたは`npm run dev`+MSW等、手段は実装担当が選ぶ)で社員向け・管理者向けのウィザードを開き、スクリーンショットを取って`assets/`のモックとの差を報告する。委譲元(メイン)も画面を開いて突合する。

## 実装前の確認事項
(上記で確定済み。ユーザーへの質問はなし)

## 実装結果(2026-12-20)

- 社員向けは「API・MCP連携」の名称・個人トークン(APIクライアント)発行機能を維持し、入口選択+`StepWizard`に再設計。管理者向け「AI連携の設定」(`/admin/ai-connect`)を新設。共通部品`StepWizard`・`CopyableValue`、`lib/mcpEndpoint.ts`、手順文言`aiConnectGuides.ts`(`getEmployeeGuide`/`getAdminGuide`)を追加。
- 実装時の差分: 日時は同ページの既存書き方(`toLocaleDateString('ja-JP')`)、個人トークンの422はステップ3の確認欄に項目名つきで表示、画面は外側`Card`内の2セクション、複数行コピーは`MULTILINE_COPY_LABELS`で判定。
- 検証: frontend全体 2092件成功・tsc 0・oxlint error 0。Storybook+Playwrightで画面を撮影しモックと突き合わせ済み(接続日列・入口・ウィザードを確認)。実機(Claude/ChatGPT/Muse)での確認は未実施。
