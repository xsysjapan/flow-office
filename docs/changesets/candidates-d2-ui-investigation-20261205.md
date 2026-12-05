# D2 UIの課題 調査結果(2026-12-05)

`candidates-20261204.md` D2(`candidates-20261124.md` の #10 Dialog の大きな作業をページへ・#11 複数機能の画面の分割・#12 一覧の中の作成フォーム)の現状調査。**規模が大きいため今回は着手せず、この調査結果を保存して後日、画面群ごとに変更セットを作って進める**(2026-12-05 ユーザー判断)。行数・件数は grep ベースの概算で、画面の中身の精読と既存テストの合否確認はしていない。着手時に再確認すること。

判断の根拠: `docs/18-ui-guidelines.md`「今後の課題」(画面ごとに個別判断。2026-11-24 ユーザー判断)、`.claude/skills/ui-interaction-patterns/SKILL.md` §2.11(考慮が必要な作業は Page、Dialog は短時間の補助操作、Sheet は Filter・モバイルナビ・補助情報)・§2.25(休暇3種の管理画面は揃える)・§2.26・§3.1。

## #10 Dialog・Sheet で行っている大きな作業

### 文書に挙がっている対象
1. **勤務形態の作成・編集**: `components/WorkStyleFormModal/WorkStyleFormModal.tsx`(Dialog large、567行)。呼び出し元 `pages/workCalendar/WorkStylesPage.tsx:336`。
2. **所属変更の予約**(3箇所):
   - `pages/admin/UserManagementAccessPage.tsx:656-922`「変更予約作成」(約267行、複数明細)。このページは `section` prop で4画面に分かれる(`:83-100`)。
   - `pages/admin/UserRoleEditPage.tsx:705-875`「所属を追加/解除/グループを移動/主所属を変更」(約171行)。
   - `pages/admin/GroupDetailPage.tsx:528-628`「所属メンバーを追加/解除」(約101行)。
3. **ロールの作成・複製**: `pages/admin/RoleDefinitionPage.tsx:188-278`(約91行)。
4. **有給の付与表の新バージョン**: `pages/paidLeave/PaidLeavePolicyPage.tsx` の2つの **Sheet**(`PaidLeaveGrantPolicyEditSheet` :102-225、`PaidLeaveProportionalGrantPolicyEditSheet` :226-371)。Sheet を作業に使っており §2.11 から外れる。

### 文書にないが同じ基準に当たる候補
- `WeeklyAttendanceBulkEntryModal`(233行、呼び出し元 `WeekAttendancePage.tsx:276`)・`MonthlyAttendanceBulkEntryModal`(365行、呼び出し元 `AttendanceMonthDetailPage.tsx:348`)。同じ一括入力が `ShiftsPage.tsx:301,503` では Card で、入口が不統一。
- `DeviceDetailModal`(479行、設定フォーム・ペアリング・スコープ。`DeviceListPage.tsx:410`)。
- `RoleAssignmentSection.tsx:186-360`「Roleを割り当てる」(約175行。`RoleDefinitionPage.tsx:636` と `GroupDetailPage.tsx:303` で共用)。
- `ExternalIntegrationConnectionsPage.tsx:631`「外部連携を編集」。
- `WorkCalendarDetailPage.tsx:594-647`「カレンダー年度を作成」(約53行)。
- `AttendanceDayPage.tsx:1232-1283`「振替休日を申請する」(約52行)。

ページ化の前例: `/admin/work-calendars/new`(`WorkCalendarCreatePage`)、`/admin/paid-leave/rules/:ruleId/edit`、`/admin/groups/:id`(`id=new` で作成)、`/admin/request-types/:id`、`/admin/expense-categories/:id`。

## #11 1画面に複数機能が同居する画面

行数上位(`pages/` 配下、テスト除く): UserManagementAccessPage 1323、ShiftsPage 1409、UserRoleEditPage 1089、PaidLeavePolicyPage 1012、WorkCalendarDetailPage 992、AssetDetailPage 877、SpecialLeaveAdminPage 816、WorkCalendarDaysPage 763、AttendanceReferencePage 738、RoleDefinitionPage 650、GroupDetailPage 632、WorkStylesPage 566。

Card・Section の見出しで機能が分かれているもの:
- **シフト** `ShiftsPage.tsx`: 8 Card(シフト生成・確認 :76 / 週次の一括入力 :301 / 月次の一括入力 :503 / シフトパターン :723 / ローテーションパターン :867 / ローテーションの割当・生成 :1038 / 3交代制シフト表 :1256)。最大。テスト 753行。
- **有給** `PaidLeavePolicyPage.tsx`: 付与ルール :541 / 手動付与 :752 / 使用状況 :924(付与予定 `/admin/paid-leave/schedule` と付与ルール編集は既に別ページ)。
- **特別休暇** `SpecialLeaveAdminPage.tsx`: 種類 :109 / 自動付与ルール :344 / 手動付与 :581 / 使用状況 :757。
- **代休** `CompensatoryLeaveAdminPage.tsx`(281行): 手動付与 / 使用状況。小さい。
- **勤務形態** `WorkStylesPage.tsx`: 一般的な勤務設定 / 勤務形態の一覧 / ユーザーの月次働き方。
- **ID・管理元** `UserManagementAccessPage` の `section="identities"`: 外部ID・項目管理責任 :424 / 認証キー :640。
- **ロール** `RoleDefinitionPage.tsx`: 一覧と詳細(基本情報・アクセス権限・Feature構成・割当グループ)。選択は URL の `roleId`(§2.10 で許可)。
- **グループ** `GroupDetailPage.tsx`: 基本情報 / 所属メンバー / Role割当。
- **文書の対象外**: `UserRoleEditPage.tsx`(利用者詳細。§2.24 の正史の詳細画面にあたるので分割は要判断)、`AttendanceReferencePage.tsx`、本人の休暇画面 `MyPaidLeavePage`・`MySpecialLeavePage`・`MyCompensatoryLeavePage`(§2.25、`routeManifest` への影響を確認)。

## #12 一覧の中の作成フォーム

- `UserListPage.tsx`(`showCreate` :104、フォーム :205〜約306)。
- `DeviceListPage.tsx`(`isFormOpen` :105、フォーム :237〜約315)。
- `ExternalIntegrationConnectionsPage.tsx`(`isFormOpen` :316、フォーム :476 付近)。
- `integrations/MyIntegrationsPage.tsx`(`isFormOpen` :59、フォーム :160〜約228)。
- `GroupTypeManagementPage.tsx:85-408`(常時開いている「新規作成」Card)。
- `PaidLeavePolicyPage.tsx` 付与ルール Card 内のルール名入力(約 :620-660)。
- `AssetNumberRuleListPage.tsx`(テーブル末尾の追加行、約 :296〜340)。
- 文書にない候補: `components/AuthenticationKeysPanel/AuthenticationKeysPanel.tsx`(:59, :97, :104〜153)。

## 規模・影響(推測を含む)

- 1画面群あたり 3〜6 ファイル(ページ・フォーム部品・新ルート・`routes/pageHierarchy.ts`)。#10 は Dialog 本体の移動で合計約900行。#11 は ShiftsPage の8機能分割が最大。
- Vitest: 対応するテストが多く(WorkStyleFormModal.test 274、WorkStylesPage.test 629、UserManagementAccessPage.test 232、UserRoleEditPage.test 782、GroupDetailPage.test 465、RoleDefinitionPage.test 360、PaidLeavePolicyPage.test 706、ShiftsPage.test 753、SpecialLeaveAdminPage.test 490、UserListPage.test 271、DeviceListPage.test 353 ほか)作り直しが要る。
- E2E で探している箇所: `scenario-00-master-data`(`/admin/work-styles` の「新規作成」と名称、`/admin/paid-leave` のルール名、`/admin/shifts`)、`scenario-07`(:32 勤務形態作成フォームの既知の未対応コメント)、`scenario-10`(グループ種別のインラインフォーム :200-212、`/admin/groups` の「新規作成」、`getByRole("dialog", { name: "変更予約作成" })` :343-345 は Dialog→ページで壊れる、`/admin/access/roles`)、`scenario-11:534`、`scenario-12:112-127`、`scenario-13:68`、`scenario-15:52-62`、`scenario-17:53`。
- `App.tsx` に新ルート追加、`pageHierarchy.ts` に登録(`pageHierarchy.test.ts:38` が App.tsx との一致を確かめる)。`adminNavGroups.ts` は既存 path を使うなら変更不要。

## 推奨の分け方(着手時)

1つの変更セットにしない。画面群ごとに分ける。
- (a) 勤務形態: `WorkStyleFormModal` のページ化と `WorkStylesPage` の3機能の分割。
- (b) 所属・ID管理: 変更予約(#10)と `section` の分割(#11)、`GroupDetailPage`・`UserRoleEditPage` の所属 Dialog。
- (c) ロール: 作成・複製のページ化、`RoleAssignmentSection`(共用)。
- (d) 有給・休暇の管理: 付与表の Sheet のページ化、3種の管理画面の分割(§2.25 に合わせて同時に)。
- (e) シフト: `ShiftsPage` の8機能の分割と一括入力 Modal との関係。
- (f) 一覧の中の作成フォーム(#12): 共通の方針(ページ・Dialog・常時表示の判断基準)を先に決めてから1つの変更セットで。

## 着手前に決めること

1. 文書にない候補(一括入力 Modal・`DeviceDetailModal`・`RoleAssignmentSection`・外部連携の編集・カレンダー年度の作成・振替休日の申請・`AuthenticationKeysPanel`)を含めるか。
2. URL の形(`/admin/x/new` と `/admin/x/:id/edit` の2形式、または1ルート)。
3. 付与表の新バージョン: 通常と比例の2ページか、1ページで種別選択か。
4. #11 の分割方法: 別ページ(URL)か、同ページのタブ(`?tab=`)か。
5. 休暇3種の管理画面を同時に分けるか(代休は小さく必要性が弱い)。
6. 社員一覧のインライン作成: §2.11 の表(ユーザー作成は Page)と §3.1 の例(Dialog の例外)のどちらに寄せるか。
7. 利用者詳細(`UserRoleEditPage`)と勤怠参照(`AttendanceReferencePage`)を #11 に含めるか。
8. 本人の休暇画面まで広げるか(`routeManifest` への影響)。
