# バックオフィスタスク一覧に種別の絞り込みを追加し、キーワードから種別を外す

ステータス: 完了

## 変更要望(原文)
> タスク一覧画面で種別の絞り込みを追加して下さい。キーワードから種別は排除してください。

追加の回答(2026-12-05、AskUserQuestion):
- 選択肢の出所: 「固定リスト」
- 区分: 「月次処理しか見たことがないですが、タスクはどのように作成されるか調べ必要な区分を割り当てたいです」→ 調査後「作成経路の3区分」
- 作られなくなっている勤怠確定取消タスク(`attendance_confirmation_revert`): 「今回一緒に整理」→「分岐ごと削除」

## 背景・目的
バックオフィスタスク一覧(`/backoffice/tasks`)では種別をキーワードの部分一致でしか探せず、しかも
キーワードは種別のコード(`attendance_month_confirmation`等)に当たるため表示名では引っかからない。
種別を固定の選択肢で絞り込めるようにし、キーワードはタイトル・担当部署・担当者名の検索に絞る。

## 現状(As-Is)
- 画面: `frontend/src/pages/backOffice/BackOfficeTaskListPage.tsx`。担当者タブ+フィルターバー(キーワード・ステータス)。
  URLキーは`q`・`assignee`・`status`・`page`。表の「種別」列は`backOfficeTaskTypeLabel(task.task_type)`(未定義コードは生表示)。
- API: `backend/app/Http/Controllers/Api/BackOfficeTaskController.php` `index`。`applyListSearch`が`title`・`task_type`・
  `assigned_department`・担当者名を`like`検索。`meta.assignee_counts`はsearch・statusを適用した件数。
- docs: `docs/11-usecases-backoffice.md`「タスク一覧(検索画面)」に「キーワード: タイトル・種別・担当部署・担当者名の部分一致」。
- タスクの作成経路(investigatorで調査・ハンドラ定数とseederで確認):

| 作成経路 | 起点イベント | `source_type` | `task_type` | 担当部署 |
|---|---|---|---|---|
| 月次勤怠の承認 | `attendance_month.approved` | `attendance_month` | `attendance_month_confirmation`(固定) | 人事部 |
| 経費精算の承認 | `expense_claim.approved` | `expense_claim` | `expense_reimbursement`(固定) | 経理部 |
| 汎用申請の承認 | `workflow_request.approved`(申請種別が`requires_backoffice_task`) | `workflow_request` | 申請種別の`backoffice_task_type`(管理者の自由入力。未入力なら`general_affairs`。初期データは`business_card`・`supply_request`・`general_affairs`) | 申請種別の設定 |

- 勤怠確定取消タスク(`task_type: attendance_confirmation_revert`)は現在の実装では作られない(`20261025-attendance-month-direct-revert`で
  取消依頼の承認時に即時取消へ変更)。`docs/11` UC-B008と`docs/07` UC-A018末尾が「以前の仕様で作られた未処理タスク」の処理手順として残り、
  `BackOfficeTaskDetailPage.tsx`の`AttendanceConfirmationRevertSection`(:65〜)と分岐(:295)がそのために残されている。

## 設計前提の検証
- 正データと派生データ: `backoffice_tasks.source_type`・`task_type`はバックオフィス文脈のProjection(`BackOfficeTaskProjector`)。
  今回は読み取り(絞り込み)のみで、イベント・Projectorは変えない。
- 定義と実態: `task_type`は「固定コード2種+管理者の自由入力」が混在し、固定の選択肢にできない。`source_type`は作成経路と1対1で
  3値に閉じている(`BackOfficeTask`を作るのは上記3 Handlerと月次勤怠の履歴補完コマンド(`attendance_month`固定)のみ)。
- イベントの意味: 変更なし。
- 横展開: 他の一覧(申請一覧等)は対象外。バックオフィスのタスク一覧は1画面のみ。
- 廃止・統合で読まれなくなるもの: キーワード検索から`task_type`を外す(API・docs・placeholder)。取消タスクの分岐削除に伴い
  `AttendanceConfirmationRevertSection`と、そこでしか使わないimportを削除する。フックやAPI関数(`useRevertMonthConfirmation`等)は
  他で使われていれば残す。テスト・storyのフィクスチャで申請種別`attendance_confirmation_revert`の`backoffice_task_type`に
  `'attendance_confirmation_revert'`が入っているもの(`AttendanceMonthDetailPage.stories.tsx`・`.test.tsx`、`WorkflowRequestNewPage.test.tsx`)は
  現仕様(seeder・migrationでnull、`requires_backoffice_task: false`)に合わせて`null`にする。
  過去のmigration(`2026_10_25_000002_...`の`down`)は履歴なので変えない。
- 項目名の論理名: 選択肢・列の表示名はユーザー確認済み(論点2)。
- 一覧のページング: 既存どおり(20件/ページ)。変更なし。

## 仕様検討

### 論点1: 種別の区分(何で絞り込むか)
- 選択肢:
  - A. `source_type`(作成経路)の3区分。固定で漏れがない。申請の中の細分(名刺・備品等)はキーワード(タイトル)で探す
  - B. `task_type`のコード単位の固定リスト。管理者が新しい種別を入力すると選べない
  - C. Bに加え申請種別画面の入力も選択式にする(変更範囲が大きい)
- 決定: A
- 理由: ユーザー選択。固定リストかつ漏れがない区分は作成経路だけ。

### 論点2: 表示名
- 決定: `attendance_month`=「月次勤怠の確定」、`expense_claim`=「経費の精算」、`workflow_request`=「申請の処理」。未選択は「すべて」(既定)。
- 理由: ユーザー確認済み(論点1の選択肢文で提示)。既存の`task_type`表示名(月次勤怠の確定・経費の精算)と揃える。

### 論点3: 一覧表の「種別」列
- 選択肢:
  - A. 列も論点2の区分表示にする(絞り込みと列の値が一致する)
  - B. 列は従来どおり`task_type`を出す(`business_card`等のコードが生表示のまま。絞り込みの値と列の値が食い違う)
- 決定: A
- 理由: 同じ「種別」という見出しで絞り込みと列の値が違うと探せない。申請の細分はタイトルに申請種別名が入るので一覧上も判別できる。

### 論点4: API・URLのパラメータ
- 決定: API`GET /backoffice-tasks`にクエリ`source_type`(`attendance_month`/`expense_claim`/`workflow_request`。省略=すべて、
  それ以外は422)を追加。画面のURLキーも`source_type`(既定の「すべて」はURLに載せない。不正値は既定扱いにしてURLから消す=既存の`status`と同じ)。
  `meta.assignee_counts`にも`source_type`を適用する(§2.20「タブの軸以外の条件を適用した件数」)。
- 理由: 既存の`status`・`assignee`と同じ作りに揃える。

### 論点5: キーワードから種別を外す
- 決定: `applyListSearch`から`task_type`の`like`を削除。placeholderを「タイトル・担当部署・担当者名」に。docs/11の記述も同様に。
- 理由: 要望どおり。

### 論点6: 勤怠確定取消タスク(`attendance_confirmation_revert`)の整理
- 選択肢:
  - A. 分岐は残し表示名・フィクスチャだけ整理
  - B. 詳細画面の分岐・セクションとdocsのUC-B008を削除
- 決定: B
- 理由: ユーザー選択。
- 本番の確認: ユーザーより「取り消しタスクは存在しません」(2026-12-05)。削除による影響はない。
- 影響(参考): 本番に未処理の旧取消タスクが残っていた場合、タスク詳細画面から確定取消は実行できなくなる。
  その場合は月次勤怠画面の直接取消(UC-A018、`attendance.confirmation_revert`権限)で取り消し、タスクは通常のステータス変更で完了にする。
  一覧には「申請の処理」として出続ける。リリース前に本番で
  `SELECT COUNT(*) FROM backoffice_tasks WHERE task_type='attendance_confirmation_revert' AND status NOT IN ('completed','cancelled')` が0件か確かめることを推奨する。

## 仕様確定事項(まとめ)
### backend
- `BackOfficeTaskController::validateListRequest`に`'source_type' => ['sometimes','string', Rule::in(['attendance_month','expense_claim','workflow_request'])]`。
- `BackOfficeTask`に`scopeSourceTypeFilter(Builder, ?string)`(null=絞らない)を追加し、`index`の一覧と`assigneeCounts`の両方に適用する。
- `applyListSearch`から`->orWhere('task_type', 'like', $keyword)`を削除。
- OpenAPIの`index`のparametersに`source_type`(enum 3値、説明「種別(作成経路)。省略=すべて」)を追加。
- テスト(`backend/tests/Feature/`の既存バックオフィスタスク一覧テストに追加):
  - `source_type`ごとに該当タスクだけが返る/省略で全件
  - `assignee_counts`に`source_type`が適用される
  - 不正な`source_type`は422
  - キーワードに`task_type`のコード(例`business_card`)を入れても、タイトル等に含まなければヒットしない
### frontend
- `api/backOfficeTasks.ts`の`BackOfficeTaskListOptions`に`sourceType?: BackOfficeTaskSourceType`を足し、クエリ`source_type`で送る。
  型`BackOfficeTaskSourceType = 'attendance_month' | 'expense_claim' | 'workflow_request'`を`api/types.ts`に追加。
- `utils/statusLabels.ts`に`backOfficeTaskCategoryLabel(sourceType)`(論点2の表示名。未知値は生値)を追加。既存の
  `backOfficeTaskSourceTypeLabel`(詳細画面の「元データ」用)は変えない。
- `BackOfficeTaskListPage.tsx`:
  - フィルターバーのステータスの右隣に「種別」select(id`task-source-type-filter`、幅`filterWidth.select`、選択肢: すべて/月次勤怠の確定/経費の精算/申請の処理)。
  - URLキー`source_type`。変更時は`page`を消す。不正値はURLから消して既定扱い(既存のstatusと同じ処理に加える)。
  - `isFiltered`(Filtered Empty・「検索条件をクリア」)の判定に種別を含め、クリアで`source_type`も消す。
  - 表の「種別」列は`backOfficeTaskCategoryLabel(task.source_type)`。
  - キーワードのplaceholderを「タイトル・担当部署・担当者名」。ページ先頭のJSDocの条件一覧にも`source_type`を加える。
- `BackOfficeTaskDetailPage.tsx`: `AttendanceConfirmationRevertSection`と`task_type === 'attendance_confirmation_revert'`の分岐、
  そこでしか使わないimportを削除。`.test.tsx`の`describe('attendance_confirmation_revert task')`を削除。storyに該当があれば削除。
- フィクスチャ: `AttendanceMonthDetailPage.stories.tsx`・`AttendanceMonthDetailPage.test.tsx`・`WorkflowRequestNewPage.test.tsx`の
  申請種別`attendance_confirmation_revert`の`backoffice_task_type`を`null`に(`requires_backoffice_task`がtrueなら`false`に)。
- テスト(`BackOfficeTaskListPage.test.tsx`): 種別selectの選択でAPIに`source_type`が渡りURLに載る/URLの`source_type`が復元される/
  不正値はURLから消える/「検索条件をクリア」で消える/列に区分の表示名が出る。storyは種別を選んだ状態があれば更新。
- E2E: 追加しない(単体テストで確かめられるため)。既存のバックオフィスタスク一覧のspecがplaceholder・列の値に依存していれば修正し、そのspecだけ流す。

## 受け入れ条件
- タスク一覧のフィルターバーに「種別」(すべて/月次勤怠の確定/経費の精算/申請の処理)があり、選ぶと該当するタスクだけが表示され、タブの件数も絞られる。
- 種別の選択がURLに保持され、詳細→戻る・リロードで復元される。「検索条件をクリア」で解除される。
- キーワードに種別のコードを入れても、タイトル・担当部署・担当者名に含まれないタスクはヒットしない。placeholderとdocsから「種別」が消えている。
- 一覧の「種別」列が区分の表示名で表示され、コードが生表示されない。
- タスク詳細画面に勤怠確定取消のセクションが無く、docs/11にUC-B008が無い。docs/07の参照も更新されている。
- backend(`php artisan test`の該当テスト)・frontend(`npm run lint`・`npx tsc`・`npx vitest run`該当ファイル)がPASSする。

## 対象外
- 詳細画面の「種別」(`task_type`の表示。`business_card`等が生表示)の表示名整理。別の変更セットの候補。
- 申請種別画面の「バックオフィスタスク種別」の入力方式(自由入力のまま)。
- 本番の旧取消タスクの有無の確認・補正(上記SQLでの確認を推奨)。
- 過去のmigrationの`down`。

## ドキュメントへの影響
- `docs/11-usecases-backoffice.md`: 「タスク一覧(検索画面)」に種別の絞り込みを追加、キーワードから種別を削除、タブ件数の条件に種別を追加。UC-B008を削除。
- `docs/07-usecases-attendance.md`: UC-A018末尾のUC-B008参照の文を削除。
- `docs/16-database-schema.md`・`docs/17-events.md`: 変更なし。

## モック・アセット
なし(既存のフィルターバーにselectを1つ足すのみ)。

## 実装結果
- backend: `BackOfficeTaskController`(`source_type`の検証・一覧と`assignee_counts`への適用・OpenAPI、キーワードから`task_type`を削除)、
  `BackOfficeTask::scopeSourceTypeFilter`、`tests/Feature/BackOffice/BackOfficeTaskTest.php`(4件追加)。
- frontend: `api/types.ts`・`api/backOfficeTasks.ts`・`utils/statusLabels.ts`(`backOfficeTaskCategoryLabel`)・
  `BackOfficeTaskListPage.tsx`(種別select・URLキー`source_type`・列・placeholder)と`.test.tsx`(4件追加・2件修正)・`.stories.tsx`、
  `BackOfficeTaskDetailPage.tsx`/`.test.tsx`(確定取消セクションを削除)、取消申請種別のフィクスチャ3ファイル。
- docs: `docs/11`(タスク一覧・UC-B008削除)、`docs/07`(UC-B008参照の削除)。
- イベントのマイグレーション: 不要(イベント・Projectorの変更なし。申請種別のイベント移行は現在の`request_types`の行から作るため取消コードは残らない。
  旧取消タスクは本番に存在しない(ユーザー確認))。
- 検証: `phpunit tests/Feature/BackOffice` 60件PASS、`tsc -b`・`npm run lint` OK、`vitest --project unit`(backOffice・関連ページ・utils)239件PASS。
  E2Eは対象のspecがplaceholder・種別列に依存していない(キーワード検索はタイトル・社員名)ため流していない。
  Storybookのブラウザテスト(`--project storybook`)は、この環境のPlaywrightのブラウザ版の不一致で起動できず未実行。
