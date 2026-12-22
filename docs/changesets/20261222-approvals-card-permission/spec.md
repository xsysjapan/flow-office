# ホームの承認待ちカード・承認一覧の導線を承認権限で判定する(不具合修正)

- 日付: 2026-12-22
- ステータス: 完了(実画面で社員・承認者・管理者を確認済み 2026-12-22。実画面確認で発見。ユーザー指示 2026-12-22「お願いします」)

## 1. 事実
- 実画面確認(一般社員)で、ホームの承認待ちカードが`GET /api/workflow-requests/to-approve`で403になり、「0件 承認待ち」と黙って出る。
- 原因: `HomeDashboardPage`の`canSeeApprovals`が**Feature**(attendance.timesheet/paid_leave.requests/workflow.requests/backoffice.expenses のいずれか)だけで判定しているが、APIルートは`permission:approval.execute`を要求する(`routes/api.php` `/workflow-requests/to-approve`)。同じ`approval.execute`を、ナビの「承認一覧」(`routes/routeManifest.ts`、feature のみ)も見ていない可能性がある。

## 2. 決定
- ホームの承認待ちカードと、ナビの「承認一覧」(`/approvals`)は、**Feature(従来どおり)かつ`approval.execute`権限**を持つときだけ表示・取得する。権限が不明(`user.effective_permissions`が未取得/undefined)のときは、Featureの`featureUnknown`と同じく表示を許可し、取得に任せる(ロード中のちらつきと、旧トークンの互換のため)。
- 権限の判定は既存の流儀に合わせる(`user?.effective_permissions?.includes('approval.execute')`。ナビはrouteManifestの`permission`に相当する仕組みがあればそれを使う。無ければ小さく追加するのではなく、`adminNavGroups`のcanAccessAdminItem相当の既存判定を調べて合わせ、無理に新設しない場合は報告)。
- `/approvals`ページ自体の直アクセス時の扱いは変えない(今回は導線とカードのみ)。
- 対象外: APIの権限ルールの変更、承認待ち件数の算出。

## 3. 受け入れ条件
- [ ] `approval.execute`を持たない社員のホームに承認待ちカードが出ず、`to-approve`を呼ばない(403が出ない)。持つ社員には従来どおり件数が出る。
- [ ] ナビの「承認一覧」が、`approval.execute`を持たない社員には出ない(持つ社員・管理者には出る)。権限未取得時の既存挙動は変わらない。
- [ ] Vitest(ホーム・ナビ)・tsc・oxlintが通る。実画面(社員・承認者)で再確認する。
