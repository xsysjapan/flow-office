---
name: add-page
description: Use when adding a new routed screen to the flow-office frontend (e.g. a new page under frontend/src/pages/<domain>/). Guides composing existing components/hooks into a page, registering the route in App.tsx, adding a nav entry in AppLayout or AdminLayout, updating affected e2e specs, and writing the story + test, following the pattern in TodayAttendancePage and WorkflowRequestDetailPage.
---

# 新しいページ(画面)を追加する

flow-office のページは `frontend/src/pages/<domain>/` (attendance/workflow/paidLeave/
specialLeave/compensatoryLeave/backOffice/workCalendar/admin/auth/approvals/expense/
account/integrations/notifications等) にドメインごとに分けて置き、
`frontend/src/components/` のコンポーネントと `frontend/src/hooks/` のAPIフックを
組み合わせて作る。ページ自体は `apiFetch`を直接呼ばない。

参考実装: `frontend/src/pages/attendance/TodayAttendancePage.tsx` (一覧+アクション),
`frontend/src/pages/workflow/WorkflowRequestDetailPage.tsx` (権限に応じてUIを分岐する例)

## 手順

1. **ページに必要なdocsのユースケースを確認する**: `docs/07`〜`docs/15` の該当UCを読み、
   誰が(申請者/承認者/管理者)何をできる画面かを確認する。

2. **`frontend/src/pages/<domain>/<PageName>.tsx` を作る**(既存のドメインフォルダに
   収まらない新しい種別の画面であれば、新しいドメインフォルダを作ってよい):
   - データ取得は `.claude/skills/add-api-hook` で用意したhookを使う
   - ローディング/エラーは `LoadingState` / `ErrorMessage` コンポーネントで統一する
     (`if (isLoading) return <LoadingState />` / `if (error) return <ErrorMessage error={error} />`)
   - **画面の挙動(一覧/詳細/作成/編集の構造、保存・キャンセル・戻る、Dialog/Sheet/Pageの
     使い分け、Empty/Permissionの扱い、URL状態、用語)は`.claude/skills/ui-interaction-patterns`
     に従う。** 見た目(トークン・色・余白・variant)は`.claude/skills/ui-design-system`。
   - 見た目は `Card` / `Badge` / `Button` / `FormField` を組み合わせる。新しい見た目の
     部品が必要になったら先に `.claude/skills/add-frontend-component` でコンポーネントを
     切り出す(ページの中に直接複雑なJSXを書き続けない)。
   - ユーザーの役割によって表示するアクションが変わる場合、`useAuth()`の`user`と
     対象データの`applicant`/`approver`等を比較して分岐する
     (`WorkflowRequestDetailPage`の`isApplicant`/`isApprover`のように)。

3. **`frontend/src/App.tsx` にルートを追加する**:
   - 認証必須画面は `RequireAuth` (`frontend/src/auth/RequireAuth.tsx`) でラップされた
     `AppLayout` の子ルートとして追加する。
   - 一覧→詳細の画面がある場合、詳細は `:id` パラメータのルートにする
     (`react-router-dom`の`useParams`で読む)。
   - **`frontend/src/routes/pageHierarchy.ts`に画面名と親画面を登録する**(未登録だと網羅テストが落ちる)。
     親が`null`でない(第2階層以下の)画面は、本文の最上部に`components/BackLink`を置く。画面内から別の画面へ進む
     リンク・`navigate`には`useForwardState()`の`state`を渡し、キャンセル・削除後は`useBackTarget()`の戻り先へ
     `replace: true`で戻る(`ui-interaction-patterns` §2.26)。

4. **ナビゲーションが必要なら追加する**:
   - 一般ユーザー向け画面は`frontend/src/components/AppLayout/AppLayout.tsx`の
     `navGroups`に、既存のカテゴリ(勤怠/申請/承認/バックオフィス等)の中に項目を追加する
     (新しいカテゴリを増やすとナビが再び雑然とするので、まず既存カテゴリに収まらないか
     検討する)。
   - マスタメンテ等の管理画面は`frontend/src/components/AdminLayout/adminNavGroups.ts`に
     追加する(トップナビには出さない。管理系はすべて`/admin`配下の
     `AdminLayout`のサイドバーと`AdminDashboardPage`のカード一覧に集約する)。
   - 承認者専用/管理者専用など全員に見せたくないリンクやグループは、`useAuth()`の
     `user.roles`を見て条件表示する(`roles`プロパティ)。

   **ナビゲーションのラベルや構造を変更したら、`frontend/e2e/`配下を
   `grep -rn "リンクのラベル文字列"`で必ず検索し、影響するe2eテスト
   (`page.getByRole('link', { name: '...' })`など)を修正する。** ナビ変更はビルドや
   Vitestの単体テストだけでは検知できず壊れたまま気づかないことがある
   (例: `AppLayout`の管理系リンクを`/admin`配下に集約した際、
   `e2e/scenario-99-additional.spec.ts`が個別リンク名を直接参照していて修正が必要になった)。
   **`npx tsc --noEmit -p e2e/tsconfig.json`は型の整合性しか見ないため、実際に
   変えた画面・リンクを通るspecだけを`npm run test:e2e -- <spec>`(要 backend + mock-oidc + frontend 起動、下記参照)で
   通してから完了とする(全件は流さない。リリース前かユーザーが求めたときだけ。ユーザーの指示(2026-11-24))。** ナビにグループ見出しやカードのラベルを追加すると、
   ページ本文の既存テキストと同じ文字列がもう1か所増えることがあり、
   `getByText`/`getByRole('link', ...)`のstrict modeがそこで初めて壊れる
   (Vitestの単体テストはコンポーネント単位でナビと本文を同時に描画しないため検知できない)。
   実際に本redesignで`getByText('承認', { exact: true })`がAppLayoutの
   ナビグループ見出し「承認」と衝突し、`getByRole('link', { name: '有給ルール' })`が
   AdminLayoutのサイドバーとAdminDashboardPageのカードの2箇所にヒットして
   e2eが壊れた。対処はスコープを絞ることだが、絞り込みにも`page.locator('main')`
   のようなCSSタグセレクタではなく、`page.getByRole('main')`
   (`<main>`)/`page.getByRole('complementary')`(`<aside>`)のように
   ネイティブのランドマークroleを使う(可能な限り`getByRole`を優先し、
   `locator('main')`/`locator('.fo-badge')`のようなCSS/クラスセレクタは
   role/labelでは表現できない場合の最終手段にとどめる)。

   **e2eで画面を操作する前に、読み込みの完了を待つ。** ページを開いた直後に操作すると、上のカードの読み込みが
   終わったときに操作中の要素が画面外へ押し出されることがある(ポップオーバーの候補が`position: fixed`のまま画面外に残り、
   Playwrightが「element is outside of the viewport」で止まった)。`await expect(page.getByText('読み込み中...')).toHaveCount(0)`
   (`LoadingState`の見えない文言)のように、画面上の読み込み中の表示が無くなるのを待ってから操作する。
   `waitForLoadState('networkidle')`や`dispatchEvent('click')`での回避はしない。

5. **Storyを書く**: ページがhookでデータ取得する場合、`QueryClient`を作って
   `queryClient.setQueryData(queryKey, データ)`で該当queryKeyに値を仕込んでから
   `QueryClientProvider`でラップする(実ネットワーク呼び出しをStorybook上で発生させない)。
   `useAuth()`や`useParams()`に依存するページは`MemoryRouter`や
   `AuthContext.Provider`も一緒にラップする
   (`frontend/src/pages/workflow/WorkflowRequestDetailPage.stories.tsx`参照)。

6. **テストを書く**: ページが呼ぶapi関数を`vi.spyOn(resourceApi, 'fetchXxx')`でモックし、
   「ローディング→表示」「役割ごとに出るアクションが違う」「アクション実行でAPIが正しい
   引数で呼ばれる」を確認する。ルーティングを跨ぐ遷移がある場合は`MemoryRouter`+`Routes`
   で遷移先に目印となる要素を置いて確認する
   (`frontend/src/pages/workflow/WorkflowRequestNewPage.test.tsx`の遷移確認を参照)。

## チェックリスト (実装後)

- [ ] ページは`apiFetch`を直接呼ばず、hooksだけを使っている
- [ ] ローディング/エラー表示が`LoadingState`/`ErrorMessage`で統一されている
- [ ] 画面に出す項目名・ラベル・選択肢の表示文字・列見出しが全て論理名(日本語)で、物理名(キー・コード・ID)を生表示していない。新しい項目は表示名・表示方法をユーザーに確認した(`ui-interaction-patterns` §2.29)
- [ ] `ui-interaction-patterns`のImplementation Checklistを通した(用語・保存/キャンセル/
      戻る・Empty/Error/Permission・URL状態・行クリック挙動)
- [ ] 管理画面(`/admin`配下)は`PageHeader`(見出し+説明文。title省略時は`pageHierarchy`のtitle)を置き、管理画面以外はCardのtitleを画面名にする(h1は置かない。`ui-interaction-patterns` §2.1)
- [ ] フォームのページは`FormLayout`・`FormRow`・`FormSection`・`FormActions`を使い、送信ボタンの文言・画面名は`ui-interaction-patterns` §2.7に従う(「作成」「保存」・「〜を作成」「〜を編集」。変更セット`20261123-form-layout-standard`)
- [ ] 作成・編集・設定のフォームのページは離脱警告を付けた(`useUnsavedChangesGuard`。dirty は純粋関数、保存の後の移動は`navigateAfterSave`、`renderWithGuard`で「保存の後に確認が出ない」テスト。`ui-interaction-patterns` §2.9)
- [ ] フォームの422の項目エラーを`fieldErrors`で項目の下に出し、テストで「`fields`の全キーと未知のキー1つの422で全メッセージがちょうど1回ずつ出る」を確かめた(`ui-interaction-patterns` §2.19)
- [ ] `PageHeader`を使う画面のテストは、`MemoryRouter`の`initialEntries`に実際のルートを渡す(または`title`を明示する)。渡さないと見出しが出ない
- [ ] `App.tsx`にルートを追加し、認証が必要なら`RequireAuth`配下に置いた
- [ ] `pageHierarchy.ts`に画面名・親を登録し、第2階層以下なら`BackLink`を置いた
- [ ] 必要なら`AppLayout`の`navGroups`または`AdminLayout`の`adminNavGroups`に追加した
- [ ] ナビのラベル/構造を変えた場合、`frontend/e2e/`を該当ラベルでgrepし、
      影響するe2eスペックを修正した(`npx tsc --noEmit -p e2e/tsconfig.json`で
      型エラーがないことも確認する)
- [ ] 画面の分岐・表示・入力の検証・文言・並び順は、画面のテスト(Vitest + Testing Library、MSWなどでAPIを差し替える)で確かめ、判定・変換・整形のロジックは関数・hookに出した。E2Eは主要導線だけにする(`frontend/CLAUDE.md`「テストの方針」。ユーザーの指示(2026-11-24))
- [ ] `.stories.tsx`でReact Queryのキャッシュを事前に仕込み、実APIを叩かずに描画できる
- [ ] `.test.tsx`でapi層をモックし、`npm run test`が通る
- [ ] 変更操作は`ui-interaction-patterns` §2.12の分類で確認の有無を決め、成功を`notify.success`(トースト)、失敗を操作の直近の`ErrorMessage`で返している。
      一括操作は`BulkActionBar`/`BulkActionDialog`を使っている(§2.21)。テストで`notify`をモックして文言を確かめた
- [ ] `npm run test:storybook` と `npm run build` が通る
