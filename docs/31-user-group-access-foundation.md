# 31. ユーザー・グループ・権限・利用機能管理基盤

## 31.1 目的と対象範囲

勤怠・申請・経費等の各業務機能から共通利用する、次の管理基盤を定義する。

- ユーザーとMicrosoft Entra ID・外部HR等の外部IDの対応
- 組織、雇用区分、プロジェクト、委員会等を統一的に扱うグループ
- 現在の所属と、将来日付で適用する所属変更予約
- Feature（機能を利用できるか）とPermission（機能内で何を操作できるか）
- ユーザーまたはグループに対する、スコープ付きRoleの割当
- 外部HRとの項目別の管理責任分担、同期差分確認
- 特権操作と同期・変更履歴の監査

対象は最大100人程度の企業とする。高機能なIAMや人事ワークフローを再現せず、専門知識が
なくても運用できる範囲に限定する。

### ドメイン境界

本基盤は単一のAccessControlドメインとして扱わず、主目的に従って次の境界に分ける。

| 境界 | 管理対象 |
|---|---|
| `UserManagement` | User、ExternalIdentity、FieldAuthority、GroupType、Group、Membership、MembershipChangeSet、外部HR取込 |
| `AccessControl` | Feature、GroupFeatureAssignment、UserFeatureSuspension、Role、Permission、RoleAssignment、有効アクセス判定 |
| `SystemSettings` | システム設定の直接更新に付随する監査イベント |

GroupとMembershipの正本は`UserManagement`が所有する。`AccessControl`はGroupを認可主体または
Feature付与先としてID参照し、Membershipの読み取り結果を利用するが、Group基本情報や所属状態を
所有しない。ユーザー作成後の`ALL_USERS`所属のように複数境界をまたぐ処理は、
いずれかのドメイン集約へ混在させずApplication層のCommandHandlerで同一トランザクションに調整する。

実装上の名前空間も`App\Domain\UserManagement`、`App\Domain\AccessControl`、
`App\Domain\SystemSettings`に分離する。既存イベントのevent aliasと決定的ストリームIDは、監査ログと
イベント再生の互換性のため、名前空間の移動後も変更しない。

管理APIも境界に合わせ、ユーザー・グループ・所属・外部ID・項目権限・外部HRは
`/api/admin/user-management/*`、Feature・Role・Permission・割当・利用停止は
`/api/admin/access-control/*`に分ける。管理画面では、人事担当者が扱うユーザー・グループ・所属・
所属変更・外部HR取込を「人事・組織」に配置し、誰が何を利用できるかを決めるFeature・Role・Permission・
個別停止、外部ID・項目管理元、GroupTypeを「システム」に配置する。画面とルートは責務ごとに分離するが、
共通部品は再利用し、フロントエンドのAPIクライアントと状態管理も`userManagement`と`accessControl`に分離する。

初期データ投入も同じ境界で分け、`UserManagementSeeder`を先に、`AccessControlSeeder`を後に実行する。
期限到来済み所属変更の定期適用は`user-management:apply-membership-changes`で実行する。

Feature・Permissionの定義自体の唯一の情報源は`AccessControlCatalog`
(`app/Domain/AccessControl/AccessControlCatalog.php`)であり、`AccessControlSeeder`はここから
`SyncAccessControlCatalog`経由で反映する(初回セットアップ用)。本番は`migrate --force`のみで
`db:seed`は実行しないため、デプロイのたびに`access-control:sync-catalog`コマンドを自動実行し、
`AccessControlCatalog`にFeature・Permissionを追加するだけで管理画面(アクセス管理)の一覧に
反映されるようにしている(docs/27-release-runbook.md参照)。この同期は追加専用
(`updateOrInsert`のみ)で、Roleへの初期Permission割当や標準グループへの初期Feature割当
(`AccessControlSeeder`側にのみ残る、下記9件など)には触れない。

製品初期状態(`AccessControlSeeder`実行直後)では、`ALL_USERS`に打刻・勤怠入力・勤務表提出
(`attendance`/`attendance.clock`/`attendance.entry`/`attendance.timesheet`)、汎用申請
(`workflow`/`workflow.requests`)、休暇申請(`paid_leave`/`paid_leave.requests`)、経費入力
(`backoffice.expenses`)の9件のFeatureを標準付与する(移行済み環境の現行運用を初期値として
再現するため。真に空の状態からの導入を想定した「Featureを何も付与しない」設計ではない)。
本人スコープの基本Permissionを表す`EMPLOYEE` RoleAssignmentも`ALL_USERS`へ付与する。初回設定を
行うため、`SYSTEM_ADMINISTRATORS`にはシステム管理Featureと管理Roleを、`HUMAN_RESOURCES_USERS`
には人事管理Featureだけを明示付与する。新Featureの追加時は既存企業へ自動開放しない(上記9件は
既存の標準機能の初期値であり、新規Featureはこの対象に含めない)。開発・E2E用の追加の一般利用者
向け初期割当は`ScenarioAccessSeeder`へ分離し、この標準9件とは混在させない。シナリオ環境でも
バックオフィスタスクは`BACKOFFICE_USERS`だけへ付与し、一般利用者向けの経費入力Featureとは
分離する。

## 31.2 設計原則

### 許可モデル

従来の`users`と`roles`の多対多関連（`role_user`）および`User.roles` APIは廃止する。
既存の`role_user`は移行時に同等のユーザー直接`RoleAssignment`へ変換してからテーブルを削除する。
以後、Roleの付与元は`role_assignments`だけとし、画面表示、メニュー表示、API認可、ドメイン内判定の
いずれも旧ユーザーロールや固定ロールコードを認可根拠にしない。`user.roles_changed`と
`user.roles_migrated_from_legacy`のイベント型は過去のStoredEventを復元するためだけに残し、新規には発行しない。

標準の管理権限は`SYSTEM_ADMINISTRATORS`グループへの所属と、そのグループへ付与された管理Feature・
管理RoleAssignmentから得る。したがって、ユーザーを同グループへ追加した時点で管理メニューと対応APIが
有効になり、グループから外すと無効になる。

Roleに紐づくFeatureマスタ(`role_features`)を持ち、グループへのRole割当(作成・更新・削除)や
Role自体のFeature変更(`ChangeRoleFeatures`)が起きるたびに、そのグループの`group_feature_assignments`
がRoleの保有Featureの和集合へ自動同期される(Role→Feature自動適用。Reactorが`SyncGroupFeatures`を発行する)。
差分だけを追加・削除し、既存の割当を全消し全入れしない。ユーザー個人への直接RoleAssignmentは
引き続きFeatureを補完しない(対象外。今回自動適用されるのはグループへのRole割当のみ)。

- FeatureとPermissionは初期状態をすべてOFFとし、明示的に付与されたものだけを有効にする。
- 有効なPermissionは、ユーザーへの直接Role割当と、所属グループ経由のRole割当の和集合とする。
- 明示的Deny、親グループからの権限継承、自由記述の条件式、AWS IAM互換ポリシーは導入しない。
- Featureが無効なら、Permissionを持っていても画面・URL・API・MCPのすべてで利用不可とする。
- FeatureとPermissionの判定は必ずサーバー側でも行い、画面表示だけに依存しない。
- ルートが要求するFeatureまたはPermissionコードが製品カタログに存在しない場合は、設定不備として
  フェイルクローズする。テスト互換設定を本番環境で有効にしてはならない。

### テナント境界

本製品は`1導入環境（DB）= 1利用企業`の単一テナント方式とする。User、Group、Role等へ
`tenant_id`を持たせず、一意制約は導入環境全体に適用する。Microsoft EntraのTenant IDは
認証・外部ID照合のための外部テナント識別子であり、アプリケーション内のデータ分離キーではない。
将来、1DBで複数企業を扱う場合は認証コンテキスト、全テーブル、EventStore、キャッシュを含む
独立したマルチテナント基盤として別途設計し、部分的な`tenant_id`追加だけでは対応しない。

```text
effective_features(user) =
  union(features assigned to active groups the user belongs to)
  - user feature suspensions

effective_permissions(user, resource) =
  union(valid direct role assignments)
  + union(valid role assignments inherited through active memberships)
  filtered by assignment scope
```

Featureは「その機能自体を利用できるか」だけを表す。固定時間制、フレックス、シフト、
3交代制、残業上限等の業務設定値はFeatureに含めず、既存の勤務形態・業務ルールで管理する。

### Event Sourcingとの整合

原則として、状態変更はCommand → CommandHandler → `stored_events`を経由する。本書のテーブル名は
書き込みモデルまたはProjectionの候補であり、権限・Featureのキャッシュは派生データとして正本に
しない。例外として`system_settings`は管理者専用APIから直接更新するが、同一トランザクションで
変更内容を表す監査用イベントを`stored_events`へ追記する。これ以外の例外は個別仕様で明示する。

## 31.3 ユーザーと外部ID

`User`は人物または利用主体を表し、内部主キーには不変のUUIDを用いる。社員番号、メールアドレス、
Microsoft Object IDを主キーにしない。正社員、契約社員、派遣、パート、役員、外部承認者、
外部ベンダー、インターン、必要に応じたサービスアカウントを扱えるものとする。

```text
User
- id: UUID
- display_name
- email
- account_status: PENDING | ACTIVE | SUSPENDED | LEAVE | RETIRED | DISABLED
- source_type: LOCAL | MICROSOFT_ENTRA | EXTERNAL_HR | IMPORT
- created_at
- updated_at

ExternalIdentity
- id
- user_id
- provider
- external_tenant_id
- external_subject_id
- external_code
- email
- status
- linked_at
- last_synced_at
```

Microsoft Entra IDでは`external_subject_id`にObject ID、`external_tenant_id`にTenant IDを保持する。
メールアドレスは不変識別子として使用しない。Money Forwardや外部HRのIDも`ExternalIdentity`で
汎用的に管理し、サービス固有列を`users`へ追加しない。同一provider内の外部ID重複と、許可されて
いないTenant IDからのリンクを拒否する。リンク・解除・再リンクは監査対象とする。

退職・無効化したユーザーを物理削除せず、過去の勤怠、申請、承認、所属、権限履歴を参照可能にする。

## 31.4 項目別の管理責任

ユーザー項目または項目グループごとに管理元を保持する。

```text
FieldAuthority
- id
- field_key
- authority_type: LOCAL | EXTERNAL_HR
- provider (nullable)
- updated_at
```

例として氏名・社員番号・所属・在籍状態を外部HR、Microsoft Object ID・働き方・外部サービスIDを
本システム管理にできる。外部管理項目は通常画面と更新APIの両方で編集不可とし、管理元と最終同期
日時を表示する。将来の連携解除や管理元変更は可能な構造とする。

## 31.5 グループと所属

組織、雇用区分、プロジェクト、委員会、拠点、承認担当者集合等を`Group`で統一管理する。

```text
GroupType
- id
- code: ORGANIZATION | EMPLOYMENT | PROJECT | COMMITTEE | LOCATION | APPROVAL | CUSTOM
- name
- is_system
- status
- membership_limit_type
- max_memberships_per_user
- requires_primary_membership
- max_primary_memberships

Group
- id
- group_type_id
- name
- code
- description
- parent_group_id (nullable)
- status: ACTIVE | PLANNED_INACTIVE | INACTIVE

Membership
- id
- user_id
- group_id
- membership_kind: PRIMARY | SECONDARY | MEMBER | TEMPORARY | OBSERVER
- is_primary
- created_at
- created_by
```

システムプリセットのGroupTypeは削除不可とし、名称と表示順のみ変更可能、内部コードは変更不可と
する。独自GroupTypeは追加・編集・廃止できる。親子階層は主に組織用で、親は最大1つ、循環参照と
複数親を禁止する。階層そのものによる権限継承は行わない。

所属数制約はGroupTypeごとに設定する。例として組織は複数所属可・主所属最大1、雇用区分は最大1、
プロジェクトと委員会は複数可とする。現在のMembershipだけを制約検証の対象とせず、予約適用後の
状態をシミュレーションしてから変更セットを受理する。無効なGroupへの新規所属は許可しない。

## 31.6 将来日付の所属変更

未来の異動・所属変更は現在のMembershipに開始・終了日を混在させず、変更セットとして管理する。

```text
MembershipChangeSet
- id
- user_id
- effective_at
- source_type: MANUAL | CSV_IMPORT | EXTERNAL_HR | API
- status: DRAFT | SCHEDULED | APPLIED | FAILED | CANCELLED
- created_by
- created_at
- applied_at
- cancelled_at
- note

MembershipChangeItem
- id
- change_set_id
- operation: ADD | REMOVE | REPLACE | SET_PRIMARY
- group_type_id
- from_group_id (nullable)
- to_group_id (nullable)
- target_group_id (nullable)
- is_primary
```

UIの「置換」は内部で必要に応じて削除と追加へ展開する。適用時にはユーザー単位でロックし、同一
トランザクションで全明細を適用する。一部適用は禁止し、失敗時は全体をロールバックして`FAILED`
とする。適用順は削除、追加、主所属設定とし、最後に所属数と主所属制約を再検証する。予約は適用前
なら変更・取消でき、適用後の訂正は新しい変更セットで行う。適用後はFeature・Permissionの
キャッシュを無効化する。

## 31.7 Feature

```text
Feature
- id
- code
- name
- parent_feature_id (nullable)
- display_order
- is_selectable
- status

GroupFeatureAssignment
- id
- group_id
- feature_id
- assigned_by
- assigned_at

RoleFeature
- id
- role_id
- feature_id

UserFeatureSuspension
- id
- user_id
- feature_id
- reason
- starts_at (nullable)
- ends_at (nullable)
- created_by
```

Featureはグループにだけ付与し、複数グループの結果を和集合にする。ユーザーへの直接Feature付与は
行わない。例外的な個人停止だけを`UserFeatureSuspension`で表現する。親FeatureをONにした場合は
子Featureを初期選択するが、保存状態は各Featureの明示的な割当として扱い、親子の暗黙継承に
依存しない。Featureには業務設定値入力欄を設けない。

Roleに紐づくFeatureマスタ`RoleFeature`(`role_features`テーブル)を持ち、グループへのRole割当時に
そのグループの有効Feature(`GroupFeatureAssignment`)へRole保有Featureが自動同期される
(Role→Feature自動適用。Reactorが`SyncGroupFeatures`を発行する)。ユーザー個人への直接Role割当は
引き続きFeatureを補完しない。

## 31.8 Role・Permission・Scope

Permissionは`Resource.Action`（例: `attendance.read`, `user.view`,
`group.membership.update`）で表し、画面では業務カテゴリ別チェックボックスとして表示する。自由な条件式は
入力させない。

```text
Role
- id
- name
- description
- is_system
- status

Permission
- id
- code
- resource
- action
- description

PermissionScopeType
- permission_id
- scope_type: GLOBAL | GROUP | SELF | APPROVAL_TASK

RolePermission
- role_id
- permission_id

RoleAssignment
- id
- subject_type: USER | GROUP
- subject_id
- role_id
- scope_type: GLOBAL | GROUP | SELF | APPROVAL_TASK
- scope_group_id (nullable)
- includes_descendants
- starts_at (nullable)
- ends_at (nullable)
- status
- assigned_by
```

Roleはユーザーまたはグループへ直接付与できる。Permissionは`user.view`、`user.update`、
`group.membership.update`、`role.assign`、`feature.assign`等の業務操作単位で製品定義し、
Permissionごとに利用可能なScopeを`PermissionScopeType`で定義する。RoleAssignmentのScopeと
一致しないPermissionは実効権限へ含めない。`GLOBAL`は意図せず選ばれないよう明示選択を必須に
し、`GROUP`では対象グループと配下を含むかを指定する。対象Group未指定を全社扱いにしない。
システムRoleは削除不可・内部識別子変更不可、企業独自Roleは追加・編集・廃止可能とする。

権限`oauth_client.trust`(表示名「自動信頼ルールとブロックの管理」。全社)は、自動信頼ルールの登録・初期設定の変更・削除と、OAuth2クライアントのブロック・ブロック解除の権限で、
管理者ロールだけに付ける(docs/changesets/20261220-trusted-mcp-clients で作り、20261227-oauth-client-trust で意味と表示名を改めた。権限キーは旧`mcp_client.trust`から`oauth_client.trust`へ改名した(2026-12-28)。改名はIDを保つmigration `2026_12_28_000060_rename_mcp_client_permissions_to_oauth_client`で行う。イベント(`role.permissions_changed`など)は権限の整数IDで記録し、キーの文字列は参照マスタ`permissions`の行だけが持つため、イベントの作り直しは要らない)。
OAuth2クライアントの信頼・信頼解除・リフレッシュトークンの更新方式の変更は、この権限を要らない(ログイン済みの全ユーザー)。新規環境は`AccessControlSeeder`が
カタログの全権限を管理者ロールへ付けるが、導入前から存在する環境では`AccessControlSeeder`が既存ロールを上書きしないため、
運用コマンド`access-control:grant-oauth-client-trust-permission`(Command `GrantOAuthClientTrustPermissionCommand`。試し実行が既定。`--execute`で実行)で、
管理者ロールへ`ChangeRolePermissions`(`role.permissions_changed`)として付与する(既に付与済みなら何もしない)。

権限`oauth_client.manage`(OAuth2クライアントの管理。全社。名称「OAuth2クライアントの管理」。画面の名前は「OAuth2クライアント」)は、OAuth2クライアント(MCPクライアント)の登録・変更・
削除の権限で、管理者ロールだけに付ける(変更セット `20261224-admin-oauth-client-management` 決定8)。登録時の「信頼済みにする」は、追加の権限を要らない。既存環境では、デプロイ後に管理画面のロール権限設定で管理者ロール(admin)へ`integration.manage`(連携管理)と`oauth_client.manage`を付与する(新規環境はシーダーが付与)。

「承認できるPermission」と実際の承認担当者は分離する。Permissionは承認操作の可否だけを表し、
個々の申請の実担当者は申請時に生成される承認タスクで決定する。異動時には権限の付け替えではなく、
必要に応じて承認ルートを変更でき、その履歴を残す。

## 31.9 管理画面

- ユーザー一覧・詳細: 「人事・組織」に配置する。氏名、社員番号、メール、主所属、雇用区分、在籍状態、
  現在所属、予約変更、働き方等の人事情報を表示・編集する。グループ種別、在籍状態、アカウント状態は
  内部コードではなく日本語名称で表示する。ユーザー詳細では現在所属と予約済み変更を「グループ所属」にまとめ、
  所属の追加・解除・同一グループ種別内の移動・主所属変更ごとに、即時反映または日時指定予約を選択できる。
  同じ領域の「変更履歴」には、即時変更と予約変更を更新日時の降順で最大20件表示する。各履歴には
  操作種別と対象グループ名（移動の場合は変更元・変更先）を主情報として日時より一段目立たせ、適用日時は補助情報として
  小さく表示する。状態名は日本語で表示し、下書き・予約済みの変更は履歴から取り消せるようにする。
  主所属は同じグループ種別の中で代表として扱う所属であることを画面内で説明する。
  有効Feature、Role/Permission、付与元、個別停止、
  外部ID、項目管理元、認証キーは表示・編集しない。
- グループ管理: 「人事・組織」に配置する。グループ一覧は検索・絞り込み・一括処理と詳細画面への導線に限定し、
  名称、親グループ、状態等の個別編集と所属メンバーの追加・解除はグループ詳細画面で行う。メンバーの
  追加・解除は即時反映または日時指定予約を選択できる。グループ詳細の変更履歴には、そのグループを対象とする
  即時変更・予約変更を最大20件表示し、操作種別、対象グループ名、ユーザー名、日本語の状態名を表示する。
  下書き・予約済みの変更は履歴から取り消せるようにする。
  グループコードはサーバー側で内部生成し、一覧・詳細・作成画面には表示しない。一覧のメンバー列は人数だけを表示する。
  グループへ付与されたFeature・Role等のアクセス情報は
  人事担当者向け画面へ表示しない。
- 所属変更: 「人事・組織」の独立画面に、複数明細を扱う所属変更の下書き・予約・適用状況一覧を配置する。
  一覧にはユーザー名、操作種別、対象グループ名、適用日時、日本語の状態名を表示し、下書き・予約済みの
  変更は取り消せるようにする。予約登録フォームは常時表示せず、「変更予約作成」ボタンからモーダルで表示する。
  下書き・予約済みの変更も一覧の「変更」から同じ形式のモーダルを開き、内容を変更できるようにする。
  ユーザー詳細・グループ詳細からも、それぞれに関係する履歴を確認できる。
- 人事データ連携: 「人事・組織」の独立画面に、外部HR CSV差分取込だけを配置する。
  狭い画面では入力欄を1列にし、差分表だけを内部横スクロールさせる。
- アクセス管理: 「システム」の独立画面にFeature割当・解除、Role・Permission、RoleAssignment、
  ユーザー直接Role、個別Feature停止を配置し、「Feature」「Role・Permission」「個別停止」のタブに分ける。
  変更頻度の低い編集操作にはモーダルまたは確認ダイアログを使用する。
- ID・管理元設定: 「システム」の独立画面に外部ID、項目管理元、認証キーを配置する。
- グループ種別管理: 変更頻度が低いため「システム」の独立画面に配置する。人事担当者はグループ編集に必要な
  グループ種別一覧を参照できるが、グループ種別の追加・編集はできない。
- 権限境界: 人事担当者にはFeature・Role・Permission・外部ID・項目管理元・認証キーの管理権限を付与しない。
  メニュー非表示と直URLリダイレクトに加え、各APIでもPermissionを検証して403を返す。
  人事担当者向けFeatureはシステムグループ`HUMAN_RESOURCES_USERS`へ付与し、システム管理Featureとは分離する。
- 操作安全性: 所属・Feature・Role割当・個別停止の解除、グループ無効化等は確認ダイアログを挟む。
  編集画面やモーダル内で失敗した更新のエラーはその場に表示し、入力内容を保持して再試行できるようにする。
- レスポンシブ対応: 管理メニューはデスクトップではサイドバー、狭い画面ではSheet型メニューとして表示する。
- Role管理: Permissionを業務カテゴリ別チェックボックスで編集し、Resource/Action/Conditionの
  生入力UIは作らない。標準Roleを選択し、Permission集合を引き継いだ独自Roleを複製できる。
- RoleAssignment: 付与先、Role、対象範囲、配下を含むか、有効期間を選び、設定結果を自然文で
  プレビューする。

## 31.10 外部HR同期

初期対応はCSV差分取込とし、手動確認後に適用する。後続で定期API同期とWebhookへ拡張できる構造に
する。外部HR由来の将来日付の所属変更は`MembershipChangeSet`として登録し、適用日は手動予約と
同じ処理を使う。外部HRが現在値しか提供しない場合は、現在との差分から即時適用の変更セットを
生成してよい。同期結果と失敗理由を監査ログに残す。

## 31.11 監査とセキュリティ

ユーザー、外部ID、Group/GroupType、Membership、変更セット、Role/RoleAssignment、Feature、
個別停止、外部HR同期、承認ルート、システム設定の変更を監査対象とする。監査の正本は
`stored_events`とし、専用の監査テーブルやProjectionは作らない。監査画面は`stored_events`を
直接検索する。検索精度・検索性能に関する追加要件は設けない。

各監査対象イベントのpayloadまたはmetadataには、可能な範囲で操作者、日時、対象種別、対象ID、
操作種別、変更前後、理由、リクエストID、同期元を含める。`stored_events`は物理削除・改変しない。

- システム管理者を0人にできず、最後のシステム管理者を無効化できない。
- 自分自身への特権Role付与は企業設定により禁止できる。
- 外部HR管理項目をAPIからも更新不可にする。
- ChangeSet適用をトランザクション化し、Feature/Permission判定結果を変更後に再計算する。

## 31.12 推奨エンティティ

```text
User, UserProfile, ExternalIdentity, FieldAuthority
Group, GroupType, Membership, MembershipHistory
MembershipChangeSet, MembershipChangeItem
Role, Permission, RolePermission, RoleAssignment
Feature, GroupFeatureAssignment, UserFeatureSuspension
stored_events（監査ログとして直接検索）
```

`RoleAssignment`の付与先をポリモーフィックにする場合も、Laravelの汎用Morphを無条件に採用せず、
外部キー制約、可読性、検索性を比較して決める。初期対象はUserとGroupだけとする。

## 31.13 集約設計

テーブルや管理画面をそのまま集約境界にせず、同一トランザクションで守る不変条件ごとに次の
集約を定義する。集約間の参照はIDに限定し、他集約の現在状態が必要な検証はCommandHandlerが
読み取りモデルから取得した事実を集約へ渡す。

### User集約

- 集約ID: `user_id`
- 管理対象: Userの状態、プロフィール、利用開始・在籍状態
- 不変条件:
  - User IDは変更しない。
  - 外部管理項目を通常のユーザー更新Commandから変更しない。
  - 退職・無効化してもUserを物理削除しない。
- 主なイベント: `user.created_manually`、`user.profile_updated`、`user.synced_from_ms365`

### ExternalIdentity集約

- 集約ID: 外部IDを管理する`user_id`別の決定的ストリームID
- 管理対象: UserとMicrosoft Entra ID・外部HR等の外部IDとのリンク
- 不変条件:
  - 同じprovider・Tenant ID・Subject IDを複数Userへリンクしない。
  - 無効なUserへ新規リンクしない。
- 主なイベント: `external_identity.linked`、`external_identity.unlinked`

外部IDのシステム全体での一意性は、Handlerでの事前検証に加えてDBのunique制約でも保証する。

### FieldAuthority集約

- 集約ID: 項目管理責任カタログ用の決定的ストリームID
- 管理対象: 項目ごとの`LOCAL | EXTERNAL_HR`と外部provider
- 不変条件:
  - 外部管理項目は通常のユーザー更新Commandから変更しない。
  - 外部管理にする場合は管理providerを追跡可能にする。
- 主なイベント: `user.field_authority_changed`

### Group集約

- 集約ID: `group_id`
- 管理対象: Groupの基本情報と親Group
- 不変条件:
  - 親Groupは最大1つ。
  - 自身または子孫を親にできない。
  - INACTIVEなGroupを新規所属・新規割当の対象にできない。
  - システムGroupの内部コードを変更・削除できない。
- 主なイベント: `group.created`、`group.updated`、`group.inactivated`

GroupTypeは独立したマスタ集約とし、システム種別の内部コード、所属数制約、主所属制約を管理する。

### UserMembership集約

- 集約ID: `user_id`
- 管理対象: 1人の現在所属の集合
- 不変条件:
  - 同一Groupへの重複所属を禁止する。
  - GroupTypeごとの最大所属数と最大主所属数を超えない。
  - 主所属必須のGroupTypeでは適用後も主所属を1つ以上維持する。
  - 複数明細の適用は全成功または全失敗とし、一部適用しない。
- 主なイベント: `membership.added`、`membership.removed`、`membership.primary_changed`

所属数制約はGroup単位ではなく「1人の所属集合」に対する制約であるため、Group集約へ含めない。

### MembershipChangeSet集約

- 集約ID: `change_set_id`
- 管理対象: 適用日時、変更明細、状態遷移
- 状態遷移: `DRAFT → SCHEDULED → APPLIED | FAILED`、および適用前の`CANCELLED`
- 不変条件:
  - APPLIED、FAILED、CANCELLEDから内容を変更しない。
  - 適用時は対象UserMembership集約をユーザー単位でロックする。
  - 適用後状態をシミュレーションしてからイベントを永続化する。
- 主なイベント: `membership_change_set.created`、`scheduled`、`applied`、`failed`、`cancelled`

ChangeSet自身の状態遷移と、UserMembershipへの実際の所属変更は同一DBトランザクションで永続化する。

### GroupAccess集約

- 集約ID: `group_id`
- 管理対象: Groupに明示的に付与されたFeatureの集合
- 不変条件:
  - INACTIVEなGroup・Featureへ新規付与しない。
  - 親Feature・親Groupから暗黙継承しない。
  - 同じFeatureを重複付与しない。
- 主なイベント: `feature.assigned_to_group`、`feature.removed_from_group`

UserFeatureSuspensionは`user_id`を集約IDとする個人例外集約として扱い、直接Feature付与には拡張しない。

### Role集約

- 集約ID: `role_id`
- 管理対象: Role基本情報とPermission集合
- 不変条件:
  - システムRoleの内部コードを変更・削除しない。
  - 存在しない・無効なPermissionを含めない。
  - Role継承を持たない。
- 主なイベント: `role.created`、`role.updated`、`role.permissions_changed`、`role.inactivated`

### RoleAssignment集約

- 集約ID: `role_assignment_id`
- 管理対象: 付与先、Role、Scope、有効期間、状態
- 不変条件:
  - 付与先はUserまたはGroupだけとする。
  - `GLOBAL`は明示指定を必須とする。
  - `GROUP`では`scope_group_id`を必須とし、それ以外では指定を禁止する。
  - 開始日時は終了日時以前とする。
  - 無効なUser、Group、Roleへ新規割当しない。
- 主なイベント: `role_assignment.created`、`updated`、`removed`

### 認可判定と集約の関係

有効Feature・Permissionは複数集約を横断するため、それ自体を更新可能な集約にしない。
Membership、GroupAccess、Role、RoleAssignment、UserFeatureSuspensionから生成・計算する読み取りモデル
またはキャッシュとする。キャッシュ失効は各Projectorが担当し、キャッシュを更新するCommandは
作らない。

### 同時実行制御

- 各集約はspatie/laravel-event-sourcingのaggregate versionで楽観ロックする。
- spatieのイベントストアは集約クラスを含めずUUIDでストリームを識別するため、同じ業務IDを使う
  別集約（例: UserとExternalIdentityとUserMembership、GroupとGroupAccess）はUUID v5で集約種別を含む
  専用ストリームIDを決定的に生成する。業務上のUser ID・Group IDはイベントpayloadに保持する。
- MembershipChangeSet適用時だけは、同一Userへの複数予約の競合を防ぐためUser行または専用の
  membership lock行を`SELECT ... FOR UPDATE`でロックする。
- DBのunique・外部キー制約は集約の検証を置き換えるものではなく、競合時の最後の防衛線とする。

## 31.14 実装順序

1. User、ExternalIdentity、GroupType、Group、Membership、基本監査
2. Feature、Feature階層、GroupFeatureAssignment、有効Feature判定、UI/API/MCPガード
3. Role、Permission、RolePermission、RoleAssignment、Scope、有効権限確認画面
4. MembershipChangeSet/Item、差分UI、制約シミュレーション、予約適用・取消・失敗処理
5. CSV差分取込、FieldAuthority、外部HR管理項目、Microsoft Entra・外部サービスID連携

## 31.15 受入条件

- Feature未付与または個別停止中のユーザーは、画面・URL・API・MCPから機能を利用できない。
- MCP内のローカル下書き等、バックエンドAPIを呼ばず完結する操作も、実行前にバックエンドの
  実効Feature・Permissionを確認する。
- 複数所属グループから得るFeatureとPermissionが加算される。
- RoleをUserとGroupの双方へ、明示したScopeと有効期間付きで割り当てられる。
- GroupTypeごとの所属数・主所属・階層制約が、現在変更と予約変更の双方で検証される。
- 将来日付の複数変更が一括適用され、一部適用されない。変更・取消・失敗理由を追跡できる。
- 外部HR管理項目は編集できず、管理元・最終同期日時・CSV差分を確認してから適用できる。
- 退職・無効化後も過去の勤怠、申請、所属、権限、監査履歴を参照できる。

## 31.16 明示的な対象外

- 明示的Denyと汎用ポリシー言語
- ロール同士の継承
- 自由記述の条件式、複数ポリシーの交差条件
- 複数親Groupと親Groupからの暗黙権限継承
- UserへのFeature直接付与
- 対象Group未指定を暗黙に全社扱いすること
- Featureへの勤務・給与・経費等の業務設定値の混在
- 本格的な人事異動・採用・評価・給与ワークフロー

## 31.17 E2E検証

製品初期状態(`ScenarioAccessSeeder`適用前)の`ALL_USERS`が、31.1節で定めた標準9Feature+
`EMPLOYEE` RoleAssignment(1件)からズレていないことを、E2EのDBリセット時
(`frontend/e2e/global-setup.ts`が`POST /dev/reset-database`のレスポンスで検証する)に検査する。
新Featureの追加時にこの数が意図せず変わった場合は、`ALL_USERS`への自動開放が起きていないか
確認すること。シナリオ用アクセスを投入した後は、Playwrightで次を検証する。

- 個別Feature停止時の管理メニュー非表示、直URLリダイレクト、API 403。MCPはツール一覧からの
  非表示と直接呼出し拒否をMCP結合テストで検証する。
- 人事担当者には「ユーザー」「グループ」「所属変更」「人事データ連携」だけを表示し、「アクセス管理」
  「ID・管理元設定」を表示しない。両画面への直URLアクセスと、Feature・Role・Permission・外部ID・
  項目管理元の管理API直接呼出しが拒否されること。
- Userへの直接Role付与、Group付与、Group Scopeの配下指定、有効開始・終了日時、Role複製と
  Permission継承、実効アクセスの付与元説明。
- 複数MembershipChangeItemの一括適用と、適用直前の競合発生時に一件も反映せず、ChangeSetへ
  失敗理由を記録すること。
- 複数Group由来のFeature・Permissionの合成、およびRole・Permission・Feature・個別停止の
  `stored_events`を直接検索する監査画面への反映。
- 外部HR管理項目のローカル編集拒否、最終同期日時、無効化後のユーザー詳細と過去勤怠の参照。
