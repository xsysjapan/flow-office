# 変更セット

コード変更を伴う変更(不具合修正・小規模修正を含む)は、実装前にこのディレクトリ配下へ
`YYYYMMDD-変更名/spec.md` として仕様検討ドキュメント(変更セット)を作成し、ユーザーの
レビューを経てから実装に入る。作成手順・テンプレートは `.claude/skills/changeset/SKILL.md`
を参照。

モック画像等のアセットは各変更セット配下の `assets/` に格納する。

## 一覧

ステータスは `検討中` / `レビュー中` / `実装中` / `完了` のいずれか。フォルダ作成時に
行を追加し、ステータスが変わるたび(`spec.md`側の更新と同時に)この表も更新する。

| フォルダ | タイトル | ステータス |
|---|---|---|
| [20261220-ai-connector-mcp](./20261220-ai-connector-mcp/spec.md) | 社内AIコネクター(Claude/ChatGPT/Muse)向けMCPの再構成(laravel/mcp+Passport・SSO連携。個人のアプリ登録は維持) | 完了 |
| [20261220-deploy-pipeline-mcp](./20261220-deploy-pipeline-mcp/spec.md) | デプロイパイプラインのMCP再構成への追従(不具合修正) | 完了 |
| [20261220-setup-env-workflow](./20261220-setup-env-workflow/spec.md) | MCP連携用の環境変数をサーバーへ設定するGitHub Actions(初回のみ手動) | 完了 |
| [20261220-ci-mcp-tests-and-docs](./20261220-ci-mcp-tests-and-docs/spec.md) | mcpテストのCI追加とmcpのDBテーブル定義のドキュメント化(不具合修正) | 完了 |
| [20261220-tests-workflow-name](./20261220-tests-workflow-name/spec.md) | tests.ymlのワークフロー名をMCPを含む名前に変更 | 完了 |
| [20261220-healthcheck-wellknown](./20261220-healthcheck-wellknown/spec.md) | デプロイのヘルスチェック修正(well-known確認の404) | 完了 |
| [20261220-ai-connect-ui](./20261220-ai-connect-ui/spec.md) | AI連携の登録・利用フローのUI改善(「API・MCP連携」画面の再設計) | 完了 |
| [20261220-approver-search-hardening](./20261220-approver-search-hardening/spec.md) | 承認者候補検索の是正(部署・役職検索・名簿漏えい防止・UUID検証) | 完了 |
| [20261220-tools-list-fixture-regen](./20261220-tools-list-fixture-regen/spec.md) | tools-list-full.json の再生成手順を用意する | 完了 |
| [20261220-token-access-dedup](./20261220-token-access-dedup/spec.md) | 「フルアクセストークンか」の判定を1か所に一元化する(リファクタ) | 完了 |
| [20261220-tools-list-fixture-removal](./20261220-tools-list-fixture-removal/spec.md) | tools-list-full.json を廃止し、遅延ロードのテストを実装から導く | 完了 |
| [20261220-enable-dcr](./20261220-enable-dcr/spec.md) | DCRを有効にしてクライアントIDなしでAIアプリを接続できるようにする | 完了 |
| [20261220-dcr-default-domains](./20261220-dcr-default-domains/spec.md) | DCRの許可redirectオリジンの既定値にメジャーなAIサービスを入れる | 完了 |
| [20261220-trusted-mcp-clients](./20261220-trusted-mcp-clients/spec.md) | 管理者がMCPクライアントを「信頼」できるようにする | 検討中 |
| [20261220-input-source-display](./20261220-input-source-display/spec.md) | 入力元(操作経路)の記録・表示と、AI判断の即時反映(原則11の改定) | 完了 |
| [20261220-mcp-scenario-tests-approver](./20261220-mcp-scenario-tests-approver/spec.md) | MCPの業務シナリオテスト(2層・契約フィクスチャ)と、承認者が分かるMCPツールの設計(TDD) | 検討中 |
| [20261220-approver-permission-check](./20261220-approver-permission-check/spec.md) | 承認権限のない他者を承認者に指定した提出をbackendで拒否する | 完了 |
| [20261205-backoffice-task-type-filter](./20261205-backoffice-task-type-filter/spec.md) | バックオフィスタスク一覧に種別の絞り込みを追加し、キーワードから種別を外す | 完了 |
| [20261205-approval-requirement-in-handlers](./20261205-approval-requirement-in-handlers/spec.md) | 承認要否の判定を Controller から Handler に移し、プレースホルダの承認者を廃止する(B1) | 完了 |
| [20261205-architecture-convention](./20261205-architecture-convention/spec.md) | CQRS・Event Sourcing 適用規約の追加(業務マスター・業務設定の扱い。原則18) | 完了 |
| [20261205-ci-mysql57-and-orphan-investigation](./20261205-ci-mysql57-and-orphan-investigation/spec.md) | CI に MySQL 5.7 のジョブを足す・孤児行の調査(D3・B11) | 完了 |
| [20261205-attendance-special-leave-type-view](./20261205-attendance-special-leave-type-view/spec.md) | 勤怠・Export が読む特別休暇種別を勤怠文脈の読み取りビューにする(B3) | 完了 |
| [20261205-leave-resubmission-reason-and-lookup](./20261205-leave-resubmission-reason-and-lookup/spec.md) | 取消の再申請で取消の理由を引き継ぐ・休暇申請の個別取得API・E2E の日付(E4・E5・C5) | 完了 |
| [20261205-request-type-events](./20261205-request-type-events/spec.md) | 申請種別マスタ(request_types)のイベント化と ID の UUID 化(B4) | 実装中 |
| [20261205-approval-api-unification](./20261205-approval-api-unification/spec.md) | 承認・差戻しを共通の承認APIに統一する(B2) | 完了 |
| [20261205-approval-not-required-submit-fix](./20261205-approval-not-required-submit-fix/spec.md) | 承認不要設定のとき、承認権限のない社員が月次勤怠・経費精算を提出できない不具合の修正 | 完了 |
| [20261205-release-migration-removal](./20261205-release-migration-removal/spec.md) | リリース移行の一回限りの実装の削除と、残る作り直しのテスト高速化(D5・B5・B9・B10・D4) | 完了 |
| [20261205-compensatory-leave-validity-from-work-date](./20261205-compensatory-leave-validity-from-work-date/spec.md) | 代休の有効期限を休日出勤日からN日(既定90日)にし、システム設定で変更できるようにする(保留: 代休のフローを再検討中) | 検討中 |
| [20261205-candidates-cleanup-b-c](./20261205-candidates-cleanup-b-c/spec.md) | 候補 B・C 群の小さな是正(B6〜B8・C1〜C9) | 完了 |
| [20261205-resubmission-via-new-request-screen](./20261205-resubmission-via-new-request-screen/spec.md) | 差戻しの再申請を新規申請画面への遷移にそろえる・`correction-pending:recheck` の削除済み(A4〜A6) | 完了 |
| [20261205-self-approval-requires-permission](./20261205-self-approval-requires-permission/spec.md) | 自己承認は承認者の権限があるときだけにする(A2) | 完了 |
| [20261205-month-submit-guard-and-shiftswap-reactor](./20261205-month-submit-guard-and-shiftswap-reactor/spec.md) | 月次提出ガードを全休暇・振替休日へ広げ、振替休日の承認を勤怠の Reactor にする(A1・A3) | 完了 |
| [20261205-hide-physical-names](./20261205-hide-physical-names/spec.md) | 画面の物理名生表示の是正(24件を1件ずつ確認) | 完了 |
| [20261128-returned-is-final](./20261128-returned-is-final/spec.md) | 段階③a: 差戻しを申請の最終の結果にし、再申請は新しいワークフローにする | 完了 |
| [20261128-leave-cancellation-request](./20261128-leave-cancellation-request/spec.md) | 段階③c: 承認済みの休暇の取消を、承認の設定に従って取消の申請にする | 完了 |
| [20261128-period-leave-request](./20261128-period-leave-request/spec.md) | 段階③b: 期間・複数日の休暇を1つの申請にする | 完了 |
| [20261128-grant-rules-events](./20261128-grant-rules-events/spec.md) | 有給・特別休暇の付与ルール・付与表をイベント化し、既存の行を移行する | 完了 |
| [20261129-small-cleanups](./20261129-small-cleanups/spec.md) | 期限の表の削除・付与予定の「今日の行」の仕様の明記 | 完了 |
| [20261129-workflow-link-tables](./20261129-workflow-link-tables/spec.md) | 他の文脈が workflow_requests を直接読むのをやめ、業務ごとの対応表をイベントから作る | 完了 |
| [20261129-special-leave-type-events](./20261129-special-leave-type-events/spec.md) | 特別休暇の種別をイベント化し、種別ごとに集約・UUID にする | 完了 |
| [20261129-migration-review-fixes](./20261129-migration-review-fixes/spec.md) | PR レビューで見つかった、本番の移行が最後まで実行できない不具合の修正 | 完了 |
| [20261204-release-migration-rehearsal-fixes](./20261204-release-migration-rehearsal-fixes/spec.md) | 本番ダンプでのリハーサルで見つかった、リリース移行の検証失敗の修正 | 完了 |
| [20261204-ci-test-stability](./20261204-ci-test-stability/spec.md) | CI でだけ失敗するテスト3件の修正 | 完了 |
| [20261204-test-speed-and-migration-cleanup](./20261204-test-speed-and-migration-cleanup/spec.md) | バックエンドのテストを速くし、個別の移行コマンドを削除する | 完了 |
| [candidates-20261204](./candidates-20261204.md)(候補一覧) | 未対応の課題・変更候補(PR レビューと移行リハーサルの後) | 記録 |
| [20261128-bulk-operations](./20261128-bulk-operations/spec.md) | 段階②: 一括操作を入口1回=1つのCommandで、全部か無しかで処理する(失敗した対象と理由を返す) | 完了 |
| [20261128-remaining-entrypoints](./20261128-remaining-entrypoints/spec.md) | 原則17・15の残りの入口(利用者・カレンダー・端末・グループと初期ロール・Feature の同期・経費の明細と添付)と休暇の取消の置き場所 | 完了 |
| [20261128-single-command-entrypoints](./20261128-single-command-entrypoints/spec.md) | 段階①: まとめて保存・承認不要の申請・週の残業の振分・再判定を、入口1回=1つのCommandにする(原則17の是正) | 完了 |
| [20261127-attendance-day-leave-separate-actions](./20261127-attendance-day-leave-separate-actions/spec.md) | 勤怠の日の保存に残る休暇の処理を消し、休暇の申請・取消を「この日の操作」のメニューの別々の操作にそろえる | 完了 |
| [20261127-form-error-visibility-fixes](./20261127-form-error-visibility-fixes/spec.md) | 入力が消える・エラーが見えない不具合3件(経費の初回の保存・備品の Dialog・働き方の自動生成) | 完了 |
| [20261126-form-field-aria](./20261126-form-field-aria/spec.md) | 必須・説明文・エラーを入力欄に属性で結ぶ(候補9) | 完了 |
| [20261126-field-errors-near-fields](./20261126-field-errors-near-fields/spec.md) | 入力のエラーを項目の近くに出す(候補6) | 完了 |
| [20261126-unsaved-changes-guard-pages](./20261126-unsaved-changes-guard-pages/spec.md) | ページのフォームの離脱警告(アプリ内の移動も止める。候補7) | 完了 |
| [20261125-save-all-user-and-role](./20261125-save-all-user-and-role/spec.md) | 利用者詳細とロール詳細の「まとめて保存」(全て成功か全て戻す) | 完了 |
| [20261124-correction-pending-maintenance](./20261124-correction-pending-maintenance/spec.md) | 補正待ちの間のメンテナンス表示(管理者のログインと運用コマンドだけ通す)と、命名統一の管理画面からの実行 | 完了 |
| [20261124-e2e-flaky-fixes](./20261124-e2e-flaky-fixes/spec.md) | E2Eの不安定な失敗2件(グループの新規作成、0時をまたぐ打刻)の修正 | 完了 |
| [20261124-list-display-fixes](./20261124-list-display-fixes/spec.md) | 一覧の表示の小さな不具合(内部コード・備品のナビ・空の選択列・横スクロールの影) | 完了 |
| [20261124-leave-conflict-and-docs](./20261124-leave-conflict-and-docs/spec.md) | 差異チェックの取消済み有給の誤警告の修正、消化一覧・社員の手動作成の仕様書の明記 | 完了 |
| [20261124-remove-finished-migration-commands](./20261124-remove-finished-migration-commands/spec.md) | 本番で実行済みの移行用コマンド(7件)と専用部品の削除 | 完了 |
| [20261124-user-projection-settings-at-replay](./20261124-user-projection-settings-at-replay/spec.md) | 利用者の表示用データが作り直した時点の設定値(既定のタイムゾーン・テナントID)で作られる不具合の修正 | 完了 |
| [20261123-rebuild-drift-fixes](./20261123-rebuild-drift-fixes/spec.md) | ReadModelの作り直しでずれる不具合2件(cascade頼みの子行・一括操作の対象行ID)と一括操作の再取消の修正 | 完了 |
| [20261123-list-layout-standard](./20261123-list-layout-standard/spec.md) | 一覧画面のレイアウトの標準化(見出し・主操作・ページング・詳細条件・モバイル)と検索フォーム標準化の不具合修正 | 完了 |
| [20261123-form-layout-standard](./20261123-form-layout-standard/spec.md) | フォームのレイアウトの標準化(幅・列・セクション・ボタン・エラー・説明文) | 完了 |
| [20261123-boolean-query-param](./20261123-boolean-query-param/spec.md) | フラグ(真偽値)の扱いの標準化(クエリは1/0、社員一覧の未連携・外部HR絞り込みの422修正) | 完了 |
| [20261123-boolean-column-naming](./20261123-boolean-column-naming/spec.md) | 真偽値の列・イベント項目の命名の統一(イベントの作り直し)と paid_leave_usages の確定フラグの二重化の解消 | 完了 |
| [20261122-list-search-form-standard](./20261122-list-search-form-standard/spec.md) | 一覧の検索フォームの標準化(構成・主軸タブ・反映方式・クリア文言)と全一覧への適用 | 完了 |
| [20261122-list-action-feedback-standard](./20261122-list-action-feedback-standard/spec.md) | 一覧からの操作と変更操作のフィードバックの標準化 | 完了 |
| [20261122-backoffice-assignment-migration-admin](./20261122-backoffice-assignment-migration-admin/spec.md) | バックオフィス割当イベントの移行を管理画面の運用コマンドから実行できるようにする | 完了 |
| [20261122-backoffice-task-reassign](./20261122-backoffice-task-reassign/spec.md) | バックオフィスタスクの担当者割当とステータス変更を別イベントに分け、担当者を変更できるようにする | 完了 |
| [20261122-backoffice-others-tasks](./20261122-backoffice-others-tasks/spec.md) | バックオフィスタスク一覧を汎用検索画面にし、他の担当者のタスクも検索できるようにする | 完了 |
| [20261122-back-link-drilldown-rule](./20261122-back-link-drilldown-rule/spec.md) | 戻るリンクは「掘り下げ」で開いた画面にだけ出す(日次・週次・月次勤怠の戻る導線) | 完了 |
| [20261122-force-testing-env](./20261122-force-testing-env/spec.md) | `php artisan test` でテストが APP_ENV=local のまま動く不具合の修正 | 完了 |
| [20261122-history-event-label-guard](./20261122-history-event-label-guard/spec.md) | 履歴画面のイベント表示名の漏れを機械的に検出する | 完了 |
| [20261121-leave-history-event-detail](./20261121-leave-history-event-detail/spec.md) | 有給・特別休暇履歴でイベントコードがそのまま表示される不具合の修正 | 完了 |
| [20261121-navigation-hierarchy](./20261121-navigation-hierarchy/spec.md) | 画面階層と戻る導線のガイドライン策定と全画面への適用 | 完了 |
| [20261121-url-state-followups](./20261121-url-state-followups/spec.md) | 選択状態の復元の横展開(複数社員選択の名前表示・URLの不正値・書き方の残り) | 完了 |
| [20261115-keep-screen-selection-on-reload](./20261115-keep-screen-selection-on-reload/spec.md) | 画面の選択状態(対象社員・年月・絞り込み・ページ)をリロード後も保つ | 完了 |
| [20261114-prescribed-minutes-no-leave-reduction](./20261114-prescribed-minutes-no-leave-reduction/spec.md) | 所定労働時間を休暇で減らさず、勤怠集計の表示を「所定内労働時間」「残業時間」に揃える | 完了 |
| [20261028-bulk-entry-holidays-optional-reason](./20261028-bulk-entry-holidays-optional-reason/spec.md) | 一括入力(週次・月次)で休みの予定を表示し、確定理由を任意にする | 完了 |
| [20261025-fix-e2e-paid-leave-retry](./20261025-fix-e2e-paid-leave-retry/spec.md) | e2e(scenario-03)の有給申請の再試行で前の対象日が残って失敗し続ける不具合の修正 | 完了 |
| [20261025-paginate-my-leave-requests](./20261025-paginate-my-leave-requests/spec.md) | 自分の休暇申請の一覧(有給・特別休暇・代休)を対象日の降順でページングする | 完了 |
| [20261025-edit-leave-grant-days](./20261025-edit-leave-grant-days/spec.md) | 有給・特別休暇の付与日数を管理画面から変更する(代休は変更できない理由を出す) | 完了 |
| [20261025-hide-revoked-grants-in-my-leave](./20261025-hide-revoked-grants-in-my-leave/spec.md) | 自分の有給・特別休暇・代休の画面に、取り消した付与が残る不具合の修正 | 完了 |
| [20261025-fix-e2e-grant-target-picker](./20261025-fix-e2e-grant-target-picker/spec.md) | e2e(scenario-16)で付与対象の社員を選べない不安定さの修正 | 完了 |
| [20261025-read-model-rebuild-admin-command](./20261025-read-model-rebuild-admin-command/spec.md) | ReadModelの作り直しを運用コマンドにし、開発用シーダーをイベント経由にする | 完了 |
| [20261025-admin-read-model-rebuild](./20261025-admin-read-model-rebuild/spec.md) | 管理画面からReadModelを作り直す(全テーブルを空にしてevent-sourcing:replay) | 完了 |
| [20261024-fix-revoked-grant-remaining](./20261024-fix-revoked-grant-remaining/spec.md) | 有給付与の取消の不具合の修正(取り消した付与に残日数が残る・消化済みの最新付与を取り消せない) | 完了 |
| [20261025-attendance-month-direct-revert](./20261025-attendance-month-direct-revert/spec.md) | 承認済みの月次勤怠を未提出に戻す経路の見直し(バックオフィスの直接取消・取消依頼の承認で即時取消) | 完了 |
| [20261024-attendance-confirmation-revert-entry](./20261024-attendance-confirmation-revert-entry/spec.md) | 月次勤怠画面から「勤怠確定取消依頼」を作成する導線の追加 | 完了 |
| [20261024-paid-leave-release-rehearsal](./20261024-paid-leave-release-rehearsal/spec.md) | PR#121のリリースのリハーサル手順書を作り、リハーサルで見つかった手順の不備を直す | 完了 |
| [20261023-fix-pr121-ci](./20261023-fix-pr121-ci/spec.md) | PR#121のCIの失敗(backendのテスト4件・MySQLのmigration)を直す | 完了 |
| [20261021-fix-scenario-08-paid-leave-batches](./20261021-fix-scenario-08-paid-leave-batches/spec.md) | e2eのscenario-08で失敗している有給バッチの2件を直す | 完了 |
| [20261021-paid-leave-schedule-recalc-on-assignment-change](./20261021-paid-leave-schedule-recalc-on-assignment-change/spec.md) | 勤務形態の割当の削除・月替わりで付与予定を再計算する | 完了 |
| [20261021-paid-leave-same-day-grants](./20261021-paid-leave-same-day-grants/spec.md) | 同じ日に複数の有給を付与できるようにする | 完了 |
| [20261021-paid-leave-aggregate-stream-id](./20261021-paid-leave-aggregate-stream-id/spec.md) | 付与予定と有給口座のAggregateIdを社員から分離する | 完了 |
| [20261021-paid-leave-schedule-reactor-tests](./20261021-paid-leave-schedule-reactor-tests/spec.md) | 付与予定の再計算Reactorのテストを復元し、再計算の不具合を直す | 完了 |
| [20261021-paid-leave-fiscal-mass-grant-and-auto-assessment](./20261021-paid-leave-fiscal-mass-grant-and-auto-assessment/spec.md) | 有給の年度はじめ一斉付与を初期値にし、出勤率の自動判定を戻す | 完了 |
| [20261020-paid-leave-schedule-page-restore](./20261020-paid-leave-schedule-page-restore/spec.md) | 有給休暇の付与予定画面の復元(有給休暇画面のボタンから遷移) | 完了 |
| [20261016-excel-note-compensatory-leave](./20261016-excel-note-compensatory-leave/spec.md) | 勤怠管理表(Excel)の備考に休暇を正しく表示する(代休の追加・特別休暇の種別名) | 完了 |
| [20261015-excel-export-submitted-month](./20261015-excel-export-submitted-month/spec.md) | 承認待ち(提出済み)の月次勤怠でExcel勤怠管理表がタイトルだけになる不具合の修正(CSVも同じ条件で出力可能に) | 完了 |
| [20261015-implementer-delegation-prompt](./20261015-implementer-delegation-prompt/spec.md) | implementerへの委譲指示のチェックリスト化 | 完了 |
| [20261015-php84-cloud-setup](./20261015-php84-cloud-setup/spec.md) | クラウドセッション用 PHP 8.4 セットアップスクリプト・SessionStartフック | 完了 |
| [20261009-keep-leave-work-type-on-edit](./20261009-keep-leave-work-type-on-edit/spec.md) | 休暇まわり(申請・承認/休暇申請/残数・使用管理/勤怠)をイベント連携で独立させる | 実装中 |
| [20261009-compensatory-leave-badge](./20261009-compensatory-leave-badge/spec.md) | 代休を取得した勤怠日に代休バッジが表示されない不具合の修正 | 完了 |
| [20260919-paid-leave-schedule-rebuild](./20260919-paid-leave-schedule-rebuild/spec.md) | 過去の有給休暇付与予定を取消+再作成する運用コマンド(付与ルール指定・管理画面実行)の追加 | 完了 |
| [20260919-prod-migration-history-collision](./20260919-prod-migration-history-collision/spec.md) | 本番マイグレーション履歴衝突によるデプロイ失敗の是正 | 完了 |
| [20260916-paid-leave-policy-change-reapply](./20260916-paid-leave-policy-change-reapply/spec.md) | 法定付与ポリシー・付与ルール変更時に未確定Scheduleを再作成する | 完了 |
| [20260914-form-submit-dom-detach-bug](./20260914-form-submit-dom-detach-bug/spec.md) | フォーム送信ボタンがクリック中にDOMから外れる不具合の調査記録 | 検討中 |
| [20260914-port-to-pr112](./20260914-port-to-pr112/spec.md) | PR#112への差分移植(ナビ再編・特定月一斉付与・NeedsReview化・利用開始日ガード・法定付与日数テーブル編集UI) | 完了 |
| [20260913-login-redirect-return-url](./20260913-login-redirect-return-url/spec.md) | ログイン時のリダイレクト元URL復帰対応(Open Redirect対策込み) | 完了 |
| [20260906-paid-leave-schedule-assessment](./20260906-paid-leave-schedule-assessment/spec.md) | 年次有給休暇 付与Schedule/Assessmentドメイン新設(将来付与予定の確認画面) | 完了 |
| [20260906-paid-leave-domain-redesign](./20260906-paid-leave-domain-redesign/spec.md) | 年次有給休暇ドメイン再設計(PaidLeaveAccountAggregate中心の再構築) | 完了 |
| [20260904-paid-leave-auto-grant-per-user-toggle](./20260904-paid-leave-auto-grant-per-user-toggle/spec.md) | 有給・特別休暇の自動付与のユーザーごと有効/無効設定 | 完了 |
| [20260831-asset-management-refinement](./20260831-asset-management-refinement/spec.md) | 備品管理ブラッシュアップ(管理番号自動採番 + ナビ再編) | 完了 |
| [20260830-equipment-management](./20260830-equipment-management/spec.md) | 備品管理機能の追加(貸出・設置・修理・紛失・廃棄・QR操作) | 完了 |
| [20260829-backoffice-task-detail-cleanup](./20260829-backoffice-task-detail-cleanup/spec.md) | 月次勤怠表示コンポーネントの統一(申請詳細・バックオフィスタスク詳細・勤怠参照画面) | 完了 |
| [20260829-attendance-confirmation-revert-ui](./20260829-attendance-confirmation-revert-ui/spec.md) | 月次勤怠の確定取消(UC-A018)フロントエンドUIの追加 | 完了 |
| [20261205-mysql57-ci-findings](./20261205-mysql57-ci-findings/spec.md) | MySQL 5.7 の CI ジョブで見つかった不具合(資産返却の日時)の修正と、SQLite 前提のテストの扱い | 完了 |
| [20261220-access-me-limited-token](./20261220-access-me-limited-token/spec.md) | 限定トークンで `/access/me` が403になる不具合の修正 | 完了 |
| [20261220-integration-scope-edit](./20261220-integration-scope-edit/spec.md) | 連携済みの許可範囲(スコープ)を後から変更できるようにする | 完了 |
| [20261220-mcp-tool-endpoint-fixes](./20261220-mcp-tool-endpoint-fixes/spec.md) | MCPツール3本の呼び先の不具合修正(存在しないAPI・ability欠落による連携の失効) | 完了 |
| [20261221-mcp-leave-balance-tool](./20261221-mcp-leave-balance-tool/spec.md) | MCPで有給の残日数を確認できるようにする | 完了 |
| [20261221-my-overview-and-leave-coverage](./20261221-my-overview-and-leave-coverage/spec.md) | 自分の情報の総合API(`GET /me/overview`)と、全休暇種別(特別休暇・代休・振替休日)のMCP対応 | 完了 |
| [20261221-compensatory-draft-consumption](./20261221-compensatory-draft-consumption/spec.md) | 代休の仮付与の消化(予約→確定時に後から充当) | 完了 |
| [20261221-ui-polish-wizard-warnings-labels](./20261221-ui-polish-wizard-warnings-labels/spec.md) | AI連携ウィザードのURL手順整理・月次勤怠の代休警告の表示・スコープ表示名の統一・実画面確認 | 完了 |
| [20261221-live-verification-fixes](./20261221-live-verification-fixes/spec.md) | 実画面確認で見つかった不具合の修正(users/me の403・月次の代休警告の偽陽性・代休画面のモバイル崩れ) | 完了 |
| [20261222-approvals-card-permission](./20261222-approvals-card-permission/spec.md) | ホームの承認待ちカード・ナビの承認一覧を承認権限で判定する | 完了 |
| [20261223-mcp-revocation-policy](./20261223-mcp-revocation-policy/spec.md) | MCP連携の失効をMCP仕様どおり401のみにし、403の非破壊化・タイムアウト・監査・調査手順で再発を防ぐ | 完了 |
| [20261223-mcp-resource-indicator](./20261223-mcp-resource-indicator/spec.md) | MCPの認可・トークン発行でresource(RFC 8707)を検証する | 完了 |
| [20261223-integration-revocation-sync](./20261223-integration-revocation-sync/spec.md) | 連携の失効をbackendと同期する(退職時の失効・mcp失効の通知・再接続時の旧連携停止・利用者への表示) | 完了 |
| [20261223-hide-revoked-integrations](./20261223-hide-revoked-integrations/spec.md) | 解除した連携を一覧から消す(終了した対象を一覧から消す基準の策定) | 完了 |
| [20261224-hide-disabled-authentication-keys](./20261224-hide-disabled-authentication-keys/spec.md) | 無効化した認証キーを一覧から消す | 完了 |
| [20261224-auth-key-disable-enable-delete](./20261224-auth-key-disable-enable-delete/spec.md) | 認証キーを「無効化(有効化できる)」と「削除(一覧から消える)」に分ける。基準§2.30の改訂 | 完了 |
| [20261224-integration-disable-enable-delete](./20261224-integration-disable-enable-delete/spec.md) | 連携(API・MCP)を「無効化(有効化できる)」と「削除(一覧から消える)」に分ける | 完了 |
| [20261224-admin-integration-delete](./20261224-admin-integration-delete/spec.md) | 管理者が全ての連携を削除できるようにする(連携管理画面) | 完了 |
| [20261224-admin-oauth-client-management](./20261224-admin-oauth-client-management/spec.md) | 管理画面でOAuth2アプリ(クライアント)を登録・保守する | 完了 |
| [20261224-remove-legacy-suspended-compat](./20261224-remove-legacy-suspended-compat/spec.md) | 認証キーの旧suspended読み替えの削除(過去データ移行ルールの見直し) | 完了 |
| [20261224-fix-ci-cache-store](./20261224-fix-ci-cache-store/spec.md) | CIの並列テストで.envのCACHE_STOREがphpunit.xmlを上書きする不具合 | 完了 |
| [20261224-punch-time-specified](./20261224-punch-time-specified/spec.md) | 打刻の時刻指定の区別(バッジ)と、MCPでの打刻の時刻指定・訂正・削除 | 完了 |
| [20261224-mcp-leave-requests](./20261224-mcp-leave-requests/spec.md) | MCPで休暇(有給・特別休暇・代休・振替休日)を申請・取消する | 完了 |
| [20261224-mcp-approvals](./20261224-mcp-approvals/spec.md) | MCPで承認待ちの確認・承認・差戻し・却下をする | 完了 |
| [20261224-hide-ungrantable-scopes](./20261224-hide-ungrantable-scopes/spec.md) | 権限のないスコープを個人トークンの画面に表示しない | 完了 |
| [20261224-integration-scope-note-text](./20261224-integration-scope-note-text/spec.md) | 個人トークンの許可する操作の固定文を、承認の連携に合わせて直す | 完了 |
| [20261224-rejection-final-state](./20261224-rejection-final-state/spec.md) | 差戻し・却下を最終状態にし、再申請は常に新しい申請にする | 完了 |
| [20261224-ui-writing-guidelines](./20261224-ui-writing-guidelines/spec.md) | システムで使われる文書(画面文言・メッセージ・通知)のガイドライン | 実装中 |
| [20261224-rejection-display-business](./20261224-rejection-display-business/spec.md) | 業務側の画面でも、却下を「却下」と表示する | 完了 |
| [20261225-backfill-verify-diagnostics](./20261225-backfill-verify-diagnostics/spec.md) | 打刻の時刻指定の移行: 検査で止まったときの診断出力(不具合修正) | 実装中 |
| [20261225-mcp-refresh-diagnostics](./20261225-mcp-refresh-diagnostics/spec.md) | MCPの401の調査を可能にする(リフレッシュ失敗の記録・401応答の標準化・手順書) | 完了 |
| [20261226-integration-revoked-token-id](./20261226-integration-revoked-token-id/spec.md) | 連携の失効後、再生でもトークンIDを空にする(打刻移行が止まった不具合の修正) | 完了 |
| [20261226-event-secret-guard](./20261226-event-secret-guard/spec.md) | イベントに秘密を入れない仕組み(方針の明文化・機械的な検査・監査画面のマスク) | 完了 |
| [20261227-refresh-attempt-log](./20261227-refresh-attempt-log/spec.md) | リフレッシュ要求の詳細な記録(Museの再送の原因調査用。DBのみ・画面なし) | 完了 |
| [20261227-confidential-client-refresh](./20261227-confidential-client-refresh/spec.md) | 機密クライアントのリフレッシュトークンは入れ替えない(Museを機密クライアントとして扱う) | 完了 |
| [20261227-oauth-client-auth-method](./20261227-oauth-client-auth-method/spec.md) | OAuthクライアントの認証方式の明示・DCRの要求の記録と置き換え | 完了 |
| [20261227-oauth-redirect-url-trust](./20261227-oauth-redirect-url-trust/spec.md) | 認定をOAuth2のリダイレクトURLの「信頼」に一本化し、自動信頼ルールを別に持つ | 検討中 |
| [20261227-client-refresh-policy](./20261227-client-refresh-policy/spec.md) | クライアントごとのリフレッシュトークンの扱い(環境変数案。`20261227-trusted-destination` に置き換え) | 廃止 |
| [20261227-trusted-destination](./20261227-trusted-destination/spec.md) | 認定を接続先(リダイレクトURI)単位にし、リフレッシュトークンの扱いを認定アプリ画面で設定する | 完了 |
| [20261226-punch-duplicate-recorded-event](./20261226-punch-duplicate-recorded-event/spec.md) | 旧システム移行で重複した打刻の記録イベントを取り除く(打刻移行に組み込み) | 完了(本番の実行はデプロイ後、許可を得て) |
| [20261226-refresh-token-reuse-detection](./20261226-refresh-token-reuse-detection/spec.md) | リフレッシュトークンの再利用検知と、ローテーションの原子化(猶予なし) | 完了 |
| [20261226-mcp-refresh-trace](./20261226-mcp-refresh-trace/spec.md) | リフレッシュ要求の詳細な記録(Museの再送の原因をDBだけで切り分ける) | 実装中 |
