# 10. 汎用申請ユースケース

## UC-W001: 申請種別を作成する

1. 管理者が申請種別を作成する
2. 名称、説明、入力項目、添付必須有無を設定する
3. バックオフィスタスクを生成するか設定する
4. 申請可能な対象者を設定する
5. 保存する

### 申請種別例

- 名刺申請
- 備品申請
- グッズ申請
- 住所変更
- 証明書発行
- アカウント発行
- 一般申請
- 勤怠確定取消依頼(承認済みの月次勤怠の確定を取り消す。承認された時点で即時に未提出に戻り、
  バックオフィスタスクは作らない。[07章 UC-A018](./07-usecases-attendance.md#uc-a018-承認済みの月次勤怠の確定を取り消す未提出に戻す)を参照)

経費精算・交通費精算は汎用申請 (`request_types`) ではなく、専用ドメイン
([30章 経費精算ユースケース](./30-usecases-expense.md)) で扱う。通勤経路変更は
専用ドメインのテンプレート管理 (UC-X002/UC-X003) に統合され、承認を要する
申請としては扱わない。

## UC-W002: 社員が申請する

1. 社員が申請種別を選択する
2. フォームに入力する
3. 添付ファイルを追加する
4. 承認者を任意の社員から選択する
5. 下書き保存または申請する
6. 申請イベントを記録する
7. 承認者へ Teams 通知する

申請作成画面はURLクエリ(`type`=申請種別コード、`title`、`form_schema`の各key)で初期値を受け取れる。他画面から申請種別・項目を入力済みの状態で開く導線に使う(例: 月次勤怠画面の勤怠確定取消依頼)。

## UC-W003: 承認者が申請を承認する

1. 承認者が申請詳細を開く
2. 申請内容、添付ファイル、履歴を確認する
3. 承認する
4. 最終承認なら申請ステータスを承認済みにする
5. バックオフィスタスクが必要な申請種別ならタスクを作成する
6. 申請者へ通知する

承認・差戻しの入口は共通のAPIだけで、経費精算・振替休日・月次勤怠・休暇(有給・特別休暇・代休)にドメイン別の承認・差戻し・承認待ち一覧のAPIは無い
(変更セット `20261205-approval-api-unification`)。承認は`POST /workflow-requests/{id}/approve`、差戻しは`POST /workflow-requests/{id}/return`、
承認待ち一覧は`GET /workflow-requests/to-approve`で行う。申請IDは、各ドメインの詳細・一覧の応答の`workflow_request_id`で得る
(振替休日は申請ごとに1件。経費精算・月次勤怠は同じ対象の最新の申請。対応表`expense_claim_workflow_links`等の`stored_event_id`が最大の行)。
月次勤怠の確定待ち(承認済みの月の確定)の一覧は`GET /attendance/months/to-approve`にあり、承認の入口ではない。

MCP(AIアプリ)からの承認(承認者本人の個人連携。変更セット `20261224-mcp-approvals`)は、承認待ち一覧・詳細・承認・差戻し・却下の
5つの`ability`で制限する(`approvals:self:read`=`to-approve`・詳細、`approvals:self:decide`=承認・差戻し・却下)。
承認者本人の連携でも、承認者でない申請・状態に反する操作はbackendが拒否する。
月次勤怠の申請(`subject_type=attendance_month`)も、承認者本人の連携から承認できる(できない操作はバックエンドが判定する)。
(以前は、MCPクライアントの信頼の依頼(`subject_type=mcp_client`)だけを連携から承認・差戻し・却下させなかったが、信頼の依頼を廃止したため、この例外は無い。changeset `20261227-oauth-client-trust` 論点7)
申請詳細(`GET /workflow-requests/{id}`)は、フルアクセス以外のトークンでは申請者・承認者・共有先のときだけ返す(403)。

承認一覧からの「まとめて承認」は、選んだワークフローの申請のIDを一括承認のAPI(`POST /workflow-requests/bulk-approve`。
上限100件・IDの重複不可・`approval.execute`)へ1回送り、1つのCommand(`ApproveWorkflowRequests`)が各件を`ApproveWorkflowRequest`で
承認する。業務側(月次勤怠・経費・休暇・振替休日・備品)の承認は、今までどおりワークフローの承認イベントを受けるReactorの連鎖で行う。
全部か無しか: 1件でも承認できないと何も承認せず、422(`code: bulk_operation_rejected`)で失敗した対象と理由の一覧を返す。
開始時点で提出済みだった申請が、同じ一括の前の件の連鎖(まとめ申請の兄弟)で承認済みになっていたら成功として飛ばす。

## UC-W003-2: 承認者が申請を却下する

`workflow_requests`本体が持つ汎用機能(全申請種別で共通利用可能。変更セット
`changesets/20260830-equipment-management/spec.md`論点2-2、`20261224-rejection-final-state`)。
却下は「今回は認められない」の判断で、終わりの状態`REJECTED`へ遷移する。差戻し(UC-W004)は「直して出し直してほしい」の判断で、
どちらも最終の結果であり、同じワークフローは提出も取消もできない。再申請は「申請し直す」で**新しい申請**を作り、
前の申請IDを保持する(`resubmission_of`。差戻しと同じ)。
業務側(有給・特別休暇・代休・取消の申請・振替休日・月次勤怠・経費)は、却下されても状態は`returned`のまま、業務のイベントの印(`isRejection`=true → 読み取り側の`is_rejection`)で「却下」と表示する。差戻しは`false`で「差戻し」(変更セット`20261224-rejection-display-business`)。

1. 承認者が申請詳細を開く
2. 却下理由を入力する
3. 却下する(`RejectWorkflowRequest`コマンド → `workflow_request.rejected`イベント。
   `workflow_requests.rejected_at`/`rejection_reason`に反映)
4. 申請者へ通知する

却下できるのは、提出済みの申請を承認者本人が却下する場合だけ(それ以外は422)。業務側(`subject_type`)を持つ申請も却下できる。
業務側の結果は差戻しと同じで、新しい状態は作らない(画面では差戻しとして扱い、却下理由を表示する。変更セット論点1 A)。

| 業務(`subject_type`) | 却下したときの業務側の結果(差戻しと同じ) |
|---|---|
| 有給・特別休暇・代休(`*_request`) | 休暇の申請は差戻しで終わる。未確定の消化記録は取り消され、残数が戻る |
| 休暇の取消の申請(`*_cancellation`) | 取消の申請は差戻しで終わる(outcome=returned)。休暇は承認済みのまま残り、残数も変わらない |
| 振替休日(`shift_swap_request`) | 申請は差戻しで終わる |
| 月次勤怠(`attendance_month`)・経費精算(`expense_claim`) | 業務の対象は差戻しと同じく編集できる状態に戻る(提出し直せる) |
| 備品の貸出(`asset_loan`) | 貸出の申請は`rejected`になる(既存の動き。`asset_loan_requests`の状態の扱いは[34章 UC-L09](./34-usecases-asset-management.md)) |

(以前は、MCPクライアントの信頼の依頼(`subject_type=mcp_client`)だけを却下できなかったが、信頼の依頼を廃止したため、この例外は無い。)

却下は画面の承認待ち一覧の「却下」タブに出る(変更セット論点3)。

## UC-W004: 承認者が差戻しする

1. 承認者が不備を確認する
2. コメントを入力する
3. 差戻しする(`workflow_request.returned`)
4. 申請者へ通知する(通知は申請・承認文脈が出す)
5. 申請者は「申請し直す」で新しい申請を作る

MCP(AIアプリ)からも差戻しできる(承認者本人の個人連携。`approvals:self:decide`。comment必須)。
差戻し・却下の使い分け(MCP `return_request`・`reject_request`の説明と同じ): 却下=今回は認められない。差戻し=直して出し直してほしい。どちらも最終の結果で、再申請は新しい申請になる。

差戻しは申請(ワークフロー)の**最終の結果**で、承認・却下・取消と同じ終わりの状態になる(変更セット
`20261128-returned-is-final`)。差戻しのワークフローは提出も取消もできない(`SubmitWorkflowRequestHandler`が拒否し、
`WorkflowRequestStatus::cancellable()`に差戻しを含めない)。再申請は**新しいワークフロー**を始める。新しい申請は
`workflow_request.drafted`の`resubmissionOf`(任意項目)で元の申請を指す。検証は、同じ申請者・元が差戻しまたは却下・同じ種類
(汎用は申請種別、それ以外は`subject_type`)。新しい申請の応答に、元の差戻しの理由(`resubmission_returned`:
コメント・差し戻した人・日時)を含める(元と違う承認者は元の申請を開けないため)。元が却下されていれば、
`is_resubmission_of_rejected`(true)と`resubmission_rejected`(却下理由`reason`・却下した人`rejected_by`・日時`rejected_at`)を返す
(差戻しのときは`resubmission_returned`を見る。`resubmission_rejected`は元が却下のときだけ値を持つ)。

「申請し直す」は、**備品の貸出を除き全て、元の項目を初期値にした新規申請の画面へ遷移する**(変更セット`20261205-resubmission-via-new-request-screen`。提出するまで何も作らない)。備品の貸出だけは専用の新規画面が無いため、下書きを作るAPI(`resubmit-draft`)を残す例外とする。

種類ごとの「申請し直す」:

| 種類 | 動き |
|---|---|
| 休暇3種(有給・特別休暇・代休) | 休暇の画面を、元の内容(日・取得単位・時間・理由・承認者)を入れて開く。送ると新しい休暇の申請とワークフロー(`resubmission_of`を受ける) |
| 月次勤怠・経費精算 | 業務の画面へ移る。業務側は差戻しで編集できる状態に戻っており、業務の画面から提出し直すと新しいワークフロー(提出のAPIが`resubmission_of`を受ける) |
| 振替休日 | 振替の申請の画面を、元の内容(対象日・振替先日・理由・承認者)を入れて開く(詳細APIの`subject`が対象日・振替先日・理由を返す) |
| 休暇の取消の申請(`*_cancellation`) | 取消の対象の休暇の画面を、取消のダイアログを元の理由・承認者を入れて開く。取消の申請は`resubmission_of`を持たない新しいワークフロー(取消の差戻しでも元の休暇は承認済みのまま) |
| 汎用の申請種別 | `/requests/new`を元の内容(フォームの値・承認者)で開き、種別は固定。元の添付は読み取り専用で「引き継ぐ」と表示し、`POST /workflow-requests`に`resubmission_of`を付けて提出すると、添付の文脈のReactorが元の添付を複製する(添付が必須の判定に通る) |
| 備品の貸出(例外) | 元の内容(フォームの値・添付)を複製した新しい下書きを作る(`POST /workflow-requests/{id}/resubmit-draft`)。添付は添付の文脈のReactorが複製する |

同じ差戻しから何度でも申し直せる(再申請は新しいワークフローで、提出するまで何も作られない)。却下された申請も同じく
「申請し直す」から新しい申請を作れる(前の申請IDを保持する。却下からの申請し直しの範囲は汎用・休暇・月次勤怠・経費・振替休日の全て)。

業務側を持つ申請では、差戻しに連動して業務の申請も差し戻された状態になる。休暇・振替休日・備品の貸出は差戻しで業務の申請も
終わる(休暇は未確定の消化記録を取り消す。備品の貸出は`asset_loan_requests.status`を`returned`にする。既存の差し戻された行は補正しない)。
月次勤怠・経費は差戻しで業務の対象が編集できる状態に戻る。過去の「差戻し→同じワークフローで再提出」の履歴(旧イベント)は
Projectorと集約が今までどおり読む(作り直しで同じ状態になる)。docs/09-usecases-paid-leave.md「差戻し・再申請・取消(休暇の共通ルール)」参照。
申請の画面の「提出する」は下書きにだけ出し、差戻しには「申請し直す」を出す。ホームの「対応待ち」に差戻しは数えない。

## UC-W005: 申請者が申請を取り消す

1. 申請者が自分の申請を開く
2. 取消可能なステータスであることを確認する
3. 取消理由を入力する
4. 取り消す(下書き・申請中のワークフローが取り消される。差戻し・承認済み・却下のワークフローは取り消せない。
   `WorkflowRequestStatus::cancellable()`に従い、承認は取り消さない(設計原則13))
5. 承認者へ通知する

業務側を持つ申請の取消は、業務側(休暇の申請など)から行う。業務側の取消が申請中のワークフローを
取り消す(`CancelWorkflowRequestOn{PaidLeave,SpecialLeave,CompensatoryLeave}RequestCancelledReactor`。
`viaReactor`のため申請者本人の確認は行わず、取消済み・承認済みのワークフローは何もしない)。
逆に、下書き・申請中のワークフローが取り消されると、業務側の申請も取り消す(休暇・備品・月次勤怠に加え、
経費精算は`CancelExpenseClaimOnWorkflowRequestCancelledReactor`、振替休日は
`CancelShiftSwapRequestOnWorkflowRequestCancelledReactor`が`viaReactor`で取り消す。取消済み・取消不可の業務側は何もしない)。

申請一覧からの「まとめて取消」は一括取消のAPI(`POST /workflow-requests/bulk-cancel`。上限100件・IDの重複不可)へ1回送り、
1つのCommand(`CancelWorkflowRequests`)が各件を`CancelWorkflowRequest`(申請者本人の確認を含む)で取り消す。
全部か無しか: 1件でも取り消せないと何も取り消さず、422(`bulk_operation_rejected`)で失敗した対象と理由の一覧を返す。
同じ一括の連鎖で既に取消済みになった件は成功として飛ばす。

## 実装上のポイント

- **取消の申請の種類(`subject_type`)**: 承認済みの休暇の取消の申請は、休暇の種類ごとの`paid_leave_cancellation`・
  `special_leave_cancellation`・`compensatory_leave_cancellation`(`subject_id`は元の休暇の申請ID。変更セット
  `20261128-leave-cancellation-request`)。休暇の申請自身(`*_leave_request`)とは別のワークフローで、承認の設定が
  承認不要なら下書きを拒否する(「承認が不要な休暇は直接取り消せます。」)。詳細の応答の`subject`・`subject_summary`は
  元の休暇の申請の内容(期間・種類・日数)で、`subject.type`は取消の申請の`subject_type`。承認で休暇が取り消され、差戻し・取下げでは
  休暇は承認済みのまま。休暇側のReactorは対応表の用途(`cancellation`)で取消の申請のワークフローを特定する(docs/09)。
- **「申請(ワークフロー)」と「業務」を分離する**: `workflow_requests`が扱うのは
  誰が・何を・いつ申請し誰が承認するかという進行状況のみで、各ドメイン固有の未確定
  ステート・金額計算・残高計算・確定処理などの業務ロジックは専用ドメイン
  (`App\Domain\PaidLeave`/`CompensatoryLeave`/`ShiftSwap`/`Expense`等)側に持たせる。
  両者は`subject_type`/`subject_id`のポリモーフィック関連で連携するに留め、
  `workflow_requests`側に業務固有の詳細な計算結果を混入させない(docs/03-architecture.md
  3.9節参照)。また、代休の付与のように承認ワークフローを経由せず自動導出・直接処理
  される「申請不要」の業務データもあるため、`workflow_requests`は申請が実際に発生した
  ケースのみを扱うものとして設計し、申請不要な業務データを無理に統合しない。
- 「申請センター」画面(自分の申請を有給・代休・特別休暇・振替休日・経費精算・月次勤怠承認
  など全ドメイン横断でステータス一覧表示する)は、専用のProjectionを別途持たず、既存の
  `workflow_requests`(全ドメインの承認ワークフローを`subject_type`/`subject_id`の
  ポリモーフィック関連で横断管理する正データ)をそのまま参照する。参照用APIは
  `GET /api/workflow-requests/mine`で、認証ユーザー本人が申請者
  (`applicant_user_id`)である行を`status`・`subject_type`で絞り込んでページネーション
  付きで返す(承認者視点の`GET /api/workflow-requests/to-approve`と対になるエンドポイント。
  レスポンス形状は共通の`WorkflowRequestResource`を使い、両APIでフロントエンドが
  同じ形として扱える。`subject_type`を持つ行には`subject_summary`として各ドメインの
  要約が付与される)。
  承認者視点の`to-approve`は、状態別件数`meta.status_counts`(submitted/approved/returned/cancelled/all。
  `year_month`を適用し`status`は適用しない)を返す。`status=all`は下書き(draft)を除く(承認一覧画面の件数付きタブに使う)。
- 申請種別 (`request_types`) はマスタ化し、フォーム項目は `form_schema` (JSON) で動的に定義する。マスタの作成・更新・無効化は `request_type.created/updated` のイベントで記録し、表は `RequestTypeProjector` が書く(IDは `code` から決まるUUID。`code` は作成後に変更できない。変更セット `20261205-request-type-events`)。
  新しい申請種別を追加する際にコード変更を必要最小限にする
  (スキル [add-workflow-request-type](../.claude/skills/add-workflow-request-type/SKILL.md) 参照)。
- 承認者は固定ルートではなく、申請ごとに任意の社員を `approver_user_id` として指定する。
  MCP(AIアプリ)からの提出では、承認者を`list_approver_candidates`で調べて指定する(docs/25)。
  承認操作は、対象申請の承認タスクに割り当てられ、かつ`approval.execute` Permissionを持つ場合
  に許可する。承認者候補にはこのPermissionを持つUser(承認ルートと同じ範囲: globalまたはapproval_taskスコープ。
  `GET /api/users/search?permission=approval.execute&matches_any_scope=1`)だけを表示する。
  自己承認(承認者に申請者本人を指定)は、申請者がこの権限を持つときだけ提出と同時に承認される。権限が無ければ
  `SubmitWorkflowRequestHandler`が提出の前に`approver_user_id`の422(「自分自身を承認者にするには、承認を実行する権限が必要です。」)で拒否し、
  Reactor経由の提出でも連鎖全体が巻き戻る。承認不要設定(月次勤怠・経費精算の`*_requires_approval=false`、経費の`approval_skip_threshold`以下)による自動承認は、承認者に申請者本人を指定していても権限を問わず提出と同時に承認される(提出イベントの`autoApproved`を`SubmitWorkflowRequest`の`autoApproval`として渡し、`viaReactor`のときだけ権限の判定を省く。変更セット `20261205-approval-not-required-submit-fix`)。承認要の設定で自分自身を承認者にする場合は従来どおり権限が必要。他者を承認者に指定した提出も、提出時に承認者が承認の権限(global・approval_task)を持つかを検査し、持たなければ`approver_user_id`の422(「指定した承認者には承認を実行する権限がありません。承認者を選び直してください。」)で拒否する(何も記録しない。変更セット `20261220-approver-permission-check`)。承認不要の自動承認(`viaReactor`かつ`autoApproval`)は承認者を持たないため、この検査を行わない。
  承認要否の判定は Controller ではなく各ドメインの提出 Handler(`SubmitAttendanceMonthHandler`・`SubmitExpenseClaimHandler`)が行う(変更セット `20261205-approval-requirement-in-handlers`)。承認要で承認者なしは `approver_user_id` の422(「承認者を指定してください。」)、承認不要(設定・しきい値以下)は承認者なし(null)で提出でき、指定されても記録しない(プレースホルダの承認者=申請者本人は廃止)。承認不要の提出は承認の記録者(`approvedByUserId`)が申請者ではなく null(システム自動承認)になり、承認依頼の通知は送らない(従来の自己承認も送らない)。
- `requires_backoffice_task` が true の申請種別は、最終承認時に
  [11章 バックオフィス処理](./11-usecases-backoffice.md) の UC-B001 でタスクを自動生成する。
  タスクの処理区分・担当部署・題名・遷移マスタは、**起票の時点**の申請種別マスタの値を起票イベント(`workflow_request.drafted`の`backofficeTaskSettings`)に
  入れたものを使う。承認の時点でマスタを変えても、既に起票された申請のタスクは変わらない(変更セット `20261129-workflow-link-tables` 論点3)。起票イベントの`requestTypeId`は申請種別のUUIDで、起票後にマスタ(名称・遷移・部署・有効)を更新しても、起票イベントの値(`backofficeTaskSettings`)は変わらない。
- 添付ファイルは [12章](./12-usecases-attachment.md) の仕組みを共通利用する。
- 申請詳細画面 (`WorkflowRequestDetailPage`) は、`subject_type`を持つ申請(有給・代休・
  特別休暇・振替休日・経費精算・月次勤怠)については`GET /api/workflow-requests/{id}`が
  返す`subject`(対象ドメインの実データ)を、承認者向け一覧画面(`ApprovalsPage`/
  `ApprovalDetailPanel`)と同じ表示ロジック(`WorkflowRequestSubjectDetail`コンポーネントで
  共有)により、対象日・日数・金額・理由等を読み取り専用の添付資料的セクションとして表示する。
  これはドメイン専用詳細ページへの遷移を代替するものではなく、申請センターから開いた
  詳細画面で内容を確認できるようにするための表示に留め、承認・却下等の操作は追加しない。
- 有給休暇・特別休暇と同様、振替休日申請 (`App\Domain\ShiftSwap`) も承認とバックオフィス処理を
  別ステータス系列で管理する専用申請ドメインとして実装する(`shift_swap_request`)。固定勤務の
  社員のみ対象。対象日・振替先日のどちらを休日→労働日にし、どちらを労働日→休日にするかは
  問わない(休日である側を基準に、休日区分・法定休日の同一週制約・週40時間の所定労働時間上限を
  申請時に検証する。ただし両方とも休日、または両方とも労働日の組み合わせは拒否する)。
  承認時に対象日・振替先日の `employee_calendar_entries` を丸ごと入れ替える。
  `system_settings.shift_swap_requires_approval` が false の場合は承認ワークフローを経由せず
  即時確定する(`special_leave_requires_approval` と同じ考え方)。申請の入口は設定で分かれ、承認が必要なら
  `POST /shift-swap/requests/workflow`(`DraftWorkflowRequest`)、不要なら`POST /shift-swap/requests`(`RequestShiftSwap`が
  申請と承認を記録)を呼び、設定と違う入口は422で拒否される(有給・特別休暇・代休も同じ。
  [9章](./09-usecases-paid-leave.md)の「申請の入口は承認の要否の設定で分かれる」)。
- 有給休暇・特別休暇・振替休日申請と同様、代休申請 (`App\Domain\CompensatoryLeave`) も承認と
  バックオフィス処理を別ステータス系列で管理する専用申請ドメインとして実装し、
  `subject_type: 'compensatory_leave_request'` で `workflow_requests` と連携する。代休の付与
  (Grant)自体は休日出勤の勤怠実績から自動導出されるが、確定済みGrantの消化申請
  (`compensatory_leave_requests`)は有給・特別休暇と同じく `DraftWorkflowRequest` に subject を
  渡して作成し、以降の提出・承認・差戻し・取消も汎用申請と同じCommand/Handlerで行う。詳細は
  [9章 代休](./09-usecases-paid-leave.md#代休appdomaincompensatoryleave)を参照。

- 備品貸出申請(`request_types.code=asset_loan`)は、上記の有給・代休等と異なり
  `subject_type`/`subject_id`のポリモーフィック関連を持たない(専用の申請ドメインAggregateを
  持たないため)。`form_data`は`asset_id`(対象備品、UUID)と`purpose`(利用目的、任意)の
  2項目のみで、承認されただけでは貸出中にはならない(承認済み申請に基づいて`App\Domain\Asset`
  側の`LendAsset`をバックオフィスが実行して初めて貸与される)。申請者・進行状況の管理は
  `workflow_requests`本体で完結し、`App\Domain\Asset`側は`asset_loan_requests`という読み取り
  専用Projectionで`workflow_requests`側のイベント(`workflow_request.submitted`/`.approved`/
  `.rejected`/`.withdrawn`/`.cancelled`)と`asset.loaned`(`loanRequestId`あり)を購読して
  反映するのみで、備品ドメイン固有の申請用Command/Eventは一切持たない。提出のときの資産ID・申請者・用途は、起票の時点に作られる
対応表`asset_loan_workflow_links`から読み、`workflow_requests`・`request_types`は読まない(変更セット `20261129-workflow-link-tables`)。承認者候補は
  `asset.manage`Permission保有者に絞る。詳細は[34章 備品管理](./34-usecases-asset-management.md)、
  `changesets/20260830-equipment-management/spec.md`論点1・論点2を参照。

### アプリ利用の依頼(subject_type=mcp_client。廃止)

OAuth2クライアントの信頼を管理者に依頼する申請(変更セット `20261220-trusted-mcp-clients`)は、**廃止した**(変更セット `20261227-oauth-client-trust` 論点7)。
OAuth2クライアントの信頼は、ログイン済みの全ユーザーが自分で設定できる(許可画面の「このOAuth2クライアントを信頼する」)ため、依頼→承認の流れは要らない。
信頼の依頼のイベント・Command・ワークフロー側のReactor・承認で信頼に変える連鎖・許可画面の依頼ボタンは無い。依頼を受け付ける入口(`POST /users/me/integrations/mcp-link-requests/certification-requests`)も無い。

- **完了済みの過去の申請の表示は残る**: 承認・差戻し・却下・取下げで終わった過去の申請(`subject_type=mcp_client`)は、申請の詳細・一覧で従来どおり読める(読み取りの経路は変えない)。表示の用語も当時のまま(「認定」)で、書き換えない。
- 未完了(下書き・承認待ち)だった依頼は、移行コマンドが取り下げにして終わらせた(本番で実行済み。移行コマンドは実行済みのため廃止。docs/27 10.1)。
- 申請種別マスタは使わない(従来どおり)。信頼の詳細は[25章 UC-I005](./25-usecases-integrations-mcp.md)。
