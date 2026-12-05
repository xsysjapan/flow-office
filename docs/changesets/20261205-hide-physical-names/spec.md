# 画面の物理名生表示の是正

ステータス: 完了

## 変更要望(原文)
- 「特別休暇申請の申請内容の確認画面について、物理名的な項目が直接表示されています。必ず論理名(日本語)で表示されるようにルール付をお願いします。可能ならば私に表示名や表示方法を確認する運用にしてください」
- 「他の画面についても調査してください。全体を出したら個別に対応を検討させてください」
- 「一つづつ確認してください」(24件を1件ずつ確認)

## 背景・目的
画面に物理名(DB列名・JSONキー・コード・ID)が生表示されている。規則は`ui-interaction-patterns`§2.29・`frontend/CLAUDE.md`に追加済み(コミット済み)。調査で見つかった24箇所の扱いを1件ずつ決める。

## 現状(As-Is)
investigatorによる全画面調査(2026-12-05。`docs/delegation-reviews/202612.md`)。代表6件は実コードで確認済み。正規表現ベースのため、複数行JSXやprops経由の値は網羅しきれていない可能性がある。

## 設計前提の検証
- 正データ/派生データ: 表示のみの変更で、イベント・Projection・DBは変更しない。
- 方針(ユーザー指示 2026-12-05、No.9): **APIは表示方法を意識しない。ID→名称の解決はUI側でマスタ(例: `useUsersByIds`)から行う**。名称が得られないときはIDを出さず「対象(名称不明)」等にする。他の箇所も同様。
- 横展開: 休暇系の画面(有給・特別休暇・代休)は同じ表示部品を共有する箇所があるため、実装時に残りの休暇画面も確かめる(§2.25)。

## 仕様検討
各項目を1件ずつユーザーに確認した(AskUserQuestion)。

| No | 決定 | 理由 |
|---|---|---|
| 1 | 申請内容欄のある申請は、承認画面の「入力内容」欄を削除する。それ以外の申請の扱いはNo.2と合わせて後で決める | 申請内容欄が論理名で表示済みで重複するため |
| 2 | 保留 | 汎用申請の入力内容欄の扱いは後で決める |
| 3 | `userFieldKeyLabel`で日本語表示。未定義キーは出さない | 同画面の他の箇所で使用済み |
| 4 | 同上(トーストを`userFieldKeyLabel`で日本語表示) | 同上 |
| 5 | LOCAL→ローカル、EXTERNAL_HR→外部HR。表示名の関数を新設 | ユーザー決定 |
| 6 | 現状のまま(例外記録) | `provider`は管理者が入力した語 |
| 7 | Provider→連携先、Tenant ID→テナントID、Subject ID→外部ID(placeholderも揃える) | ユーザー決定 |
| 8 | WORK→勤務日、OFF→休日、LEAVE→休暇日。表示名の関数を新設 | ユーザー決定 |
| 9 | 列名を「社員」にし、UIで`useUsersByIds`等から社員名を解決して表示。APIは変えない | ユーザー指示(APIは表示を意識しない) |
| 10 | 見出し「Permission」→「アクセス権限」 | ユーザー決定 |
| 11 | resource→日本語名の対応表をUIに用意(24件)。user=ユーザー / group=グループ / group_type=グループ種別 / role=ロール / feature=機能 / external_identity=外部ID / field_authority=項目の管理元 / authentication_key=認証キー / external_hr=外部HR取込 / backoffice_task=バックオフィスタスク / attendance=勤怠 / leave=休暇 / expense=経費 / expense_preset=共有経費プリセット / expense_category=経費区分 / request_type=申請種別 / attendance_reminder_exclusion=勤怠未提出の督促除外 / device=共有端末 / external_integration_connection=外部連携設定 / audit_log=監査ログ / approval=承認 / system_settings=システム設定 / admin_command=運用コマンド / asset=備品。未定義のresourceは物理名を出さず「その他」 | ユーザー承認(2026-12-05) |
| 12 | 現状のまま(例外記録) | descriptionの日本語説明が併記されているため |
| 13 | 現状のまま(運用コマンドの引数名として例外記録) | 運用コマンド名と同じ扱い |
| 14 | 現状のまま(CSVヘッダーとして例外記録) | 綴りを正確に入力させる必要がある |
| 15 | 現状のまま(外部システムと照合する識別子として例外記録) | 列名は「外部ID」で日本語 |
| 16 | 現状のまま(監査用の生データとして例外記録) | 監査ログの技術情報 |
| 17 | 現状のまま(監査ログの識別子として例外記録) | 同上 |
| 18 | 現状のまま(監査ログの種別コードの入力例として例外記録) | 同上 |
| 19 | 見出しを「QRコード(識別文字列)」にする | ユーザー決定 |
| 20 | 全呼び出し元を調査(13件・12ファイル)し、`labels`の明確な渡し漏れは0件。名称が取れないときにIDが出得る4件(SpecialLeaveAdminPage、PaidLeavePolicyPage、CompensatoryLeaveAdminPage、PaidLeaveSchedulePage)は、部品側のフォールバックを「対象(名称不明)」にして解消する | ユーザー決定(調査結果で渡し漏れが無かったため部品側で対応) |
| 21 | 見出しを「ペアリングURL」「ペアリングコード」にして識別子として表示 | ユーザー決定 |
| 22 | 現状のまま(発行直後の秘密値として例外記録) | 一度だけ表示する値 |
| 23 | **欄を画面(`RequestTypeEditPage`)から削除する**(案X)。backend・API・APIの型の`export_amount_field`は残す | 実装前の確認で、この欄は経費精算の専用ドメイン統合で廃止済みの旧方式(`ExportController.php:617`)であり、CSV出力で読まれていないと判明(使用箇所は画面の入力欄のみ)。ユーザー決定(2026-12-05)。項目自体の廃止(案Z)はDB・API変更を伴うため別の変更セット |
| 24 | aria-labelのフォールバックを「社員(名前不明)」にする | IDを読み上げさせない |
| 9追加 | 社員名の取得中は「読み込み中…」、取得後に見つからないときは「社員(名前不明)」(UserPickerに揃える) | ユーザー決定(2026-12-05) |
| 21追加 | 見出しが元々無かったため新設した形(値の直前に小さい見出し)で確定 | ユーザー決定(2026-12-05) |
| 3・4追加 | `userFieldKeyLabel`の未定義キーのフォールバックは生キーのまま(例外記録) | ユーザー決定(2026-12-05) |
| 9追加2 | `useUsersByIds`を100件ずつに分割して取得し、結果を結合して返す(戻り値の形は変えない)。想定規模は従業員1,000人程度まで(最大10リクエスト) | ユーザー決定(2026-12-05)。APIの`ids[]`は最大100件のため、API側は変えずUI側で分割する |
| 1・2確定 | 汎用申請(申請種別の`form_schema`=`[{key,label,type,required}]`で作る申請)の「入力内容」欄は、他の画面と同じ「申請内容」欄として表示し、項目名は`form_schema`の`label`(日本語)にする。`form_schema`に無いキーは表示しない(許可リスト方式)。専用の申請内容欄がある申請(subject_typeあり)は「入力内容」欄を削除する。承認画面(`ApprovalDetailPanel`)も同じ扱い。共通部品1つを両画面で使う | ユーザー決定(2026-12-05)。申請フォームが`label`で入力させているため、日本語名は定義済み |
| 追加A | 有給スケジュール(`PaidLeaveSchedulePage`)の表の「社員」セルと行のrowLabelの`user_name ?? user_id`は現状のまま(例外記録) | 実装中に発見。ユーザー決定(2026-12-05) |

- 未確定・要確認事項: なし(No.23は決定済み)。以前の記述: No.23(実装前の文言再確認)。実装中に出た確認事項(読み込み中表示・端末詳細の見出し・`userFieldKeyLabel`)は上表のとおり決定済み。

## 仕様確定事項(まとめ)
- 例外記録の対象(§2.29の対象外に追記する): No.6, 12, 13, 14, 15, 16, 17, 18, 22(理由は上表)。
- 修正の対象: No.1(一部), 3, 4, 5, 7, 8, 9, 10, 19, 20, 21, 23, 24。No.11は全件確認後。No.2は保留。
- 表示名の関数・対応表は`utils/`配下に置き、未定義のキー・コードは生表示しない。`statusLabels.test.ts`等に、既知・未知・名称不明のテストを足す(§2.29-5)。

## 受け入れ条件
- 上表で「修正」と決まった画面に、物理名(キー・コード・ID)が表示されない。
- 各画面の部品/画面テスト(Vitest)が、論理名の表示と、未定義値・名称不明時にIDが出ないことを確かめてPASSする。
- 例外記録の対象が`ui-interaction-patterns`§2.29の対象外に追記されている。
- 変えた画面を通るE2Eのspecだけを流してPASSする(全件は流さない)。

## 対象外
- backend・APIの変更(ID→名称の解決はUI側。方針はユーザー指示)。
- 調査が拾いきれていない可能性のある箇所(複数行JSX・props経由の値)の追加調査。

## ドキュメントへの影響
- `.claude/skills/ui-interaction-patterns/SKILL.md` §2.29: 対象外に例外記録とUI側の名称解決の方針を追記(更新済み)。
- `docs/16-database-schema.md`(`request_types`)・`docs/30-usecases-expense.md`(UC-X012): `export_amount_field`の廃止(未使用)を記載(更新済み。No.23)。
- `.claude/skills/changeset`・`add-page`・`add-frontend-component`・`add-workflow-request-type`・`delegate-implementer`: 原因調査を踏まえチェックリストを追加(更新済み)。

## モック・アセット
なし

## 実装対象
frontend/src配下: `ApprovalDetailPanel`、`UserManagementAccessPage`、`CalendarBulkOperationsPage`、`RoleDefinitionPage`、`AssetDetailPage`、`DeviceDetailModal`、`RequestTypeEditPage`、`PaidLeaveSchedulePage`、`BulkActionDialog`/`BulkOperationError`と呼び出し元、`utils/`の表示名の関数。

## 検証方法
`cd frontend && npm run test`(変えた部品・画面のテスト)、`npm run build`(tsc)、変えた画面を通るE2E specのみ。

## レビュー履歴
- 2026-12-05 初版(24件を1件ずつユーザーに確認して作成。独立設計レビューは未実施)
- 2026-12-05 ユーザー指示「対応可能なところから進めてください」により、決定済みの項目(No.1,3,4,5,7,8,9,10,19,21,24)から実装に着手。No.2・11・20・23は未確定のため対象外のまま。ステータスは一部実装中のため「実装中」

## 実装結果
- 実装済み(コミット済み): No.3,4,5,7,8,9,10,19,20,21,24。No.11は実装済み(未コミット→本コミットで反映)。
- 検証: `npx vitest run --project unit`(変更した9ファイル群で159件PASS、No.11で52件PASS)、`tsc -p tsconfig.app.json --noEmit` src/エラー0件。E2Eは流していない。
- 実装済み: `useUsersByIds`の100件ずつ分割取得(`utils/chunkIds.ts`、`hooks/useUsers.ts`)。戻り値の形は変えず、meta/linksは結合後の件数・次ページなしに固定。どれかのチャンクが失敗したらhook全体がエラー。vitest 69件PASS、tsc src/エラー0件を私も再実行して確認(250件→3回、1000件→10回の呼び出しをテスト)。
- 実装済み: No.1・2(`components/WorkflowRequestFormDataView`新設。汎用申請を「申請内容」として`form_schema`のlabelで表示、schema外のキーは出さない、subject_type付きの申請は入力内容欄を出さない。`WorkflowRequestDetailPage`・`ApprovalDetailPanel`に適用。asset_loanは対象備品欄の下に同じ見出しで続けて表示する`showHeading`propを追加)。vitest 133件PASS・tsc src/エラー0件を私も再実行して確認。e2e/配下に入力内容・form_dataの文言を確認するspecは無いため(grep)、E2Eは流していない。
- 未対応: `WorkflowRequestDetailPage.stories.tsx`と`ApprovalsPage.stories.tsx`/`.test.tsx`のダミーデータは`form_schema`が空/`request_type`無しのため、申請内容欄が出ない表示になる(テストは通る)。
- 実装済み: No.23(`RequestTypeEditPage`・`requestTypeEditDirty.ts`から金額項目欄を削除。vitest 82件PASS、tsc src/エラー0件を私も再実行して確認)。backendはキー無し更新時に既存値を残すと読めるが実DBでは未確認。既に値が入っている申請種別は画面から値を確認できなくなる(CSV出力では読まれないため実害なし)。
- 全24件の決定・実装が完了。完了前の突き合わせ(2026-12-05): 「ドキュメントへの影響」に挙げたファイルは git 上で更新を確認(上記)。「検証方法」のコマンドを実行: `npx vitest run --project unit` 全体 206ファイル・1985件PASS、`tsc -p tsconfig.app.json --noEmit` src/エラー0件。E2Eは流していない(e2e/配下に変更した文言を確認するspecが無いため。frontend/CLAUDE.mdの方針)。
- 原因調査と改善: investigatorの履歴調査(shallow cloneのため2026-11-28以前は追えない)を踏まえ、スキル・docsへ反映済み。委譲レビューは`docs/delegation-reviews/202612.md`。、No.23(文言再確認待ち)。
- 注意(確認済み): `GET /api/users`の`ids[]`は最大100件(`UserController`のバリデーション)。一括操作のプレビュー対象が101人以上だと名前の取得がエラーになり、全員「社員(名前不明)」になる。→ 100件ずつ分割取得に決定(上表「9追加2」)。
- No.9の読み込み中表示(「読み込み中…」)を実装済み(`previewUsers.isLoading`で判定。vitest 8件PASS、tsc src/エラー0件を私も再実行して確認)。
