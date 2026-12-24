# 受け入れ条件(打刻の時刻指定の区別・MCPの打刻の時刻指定/訂正/削除)

打刻に「押した時刻か、利用者が指定した時刻か」の区別(`is_time_specified`)を持たせ、画面に「時刻指定」バッジを出す。あわせて、MCPで打刻の時刻指定・訂正・削除ができるようにする。仕様は [spec.md](./spec.md)。

- 結果の基準: 自動テストが通ったもの(backend 3264・mcp 447・frontend 2264 通過)と、2026-12-24の実機確認で確かめたものだけ「合格」。根拠が無いものは「未確認」、仕様や実装と食い違うものは「不合格」。
- 「実機」= 2026-12-24の実機確認。「差分」= git差分での記載確認(自動テストではない)。
- 休暇の申請(代休・振替を含む)・承認のMCPは別の変更セット(`20261224-mcp-leave-requests`・`20261224-mcp-approvals`)の条件で、本表の対象外。

## 受け入れ条件

### 画面

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| G1 | 画面 | 勤務日画面の打刻ログで、時刻を指定して記録した打刻の行に「時刻指定」バッジが表示される | `AttendanceDayPage.test.tsx`「shows the 時刻指定 badge only on punches recorded with a specified time」/ 実機 | 合格 |
| G2 | 画面 | 勤務日画面の打刻ログで、打刻ボタンで押した打刻(`false`)の行に「時刻指定」バッジは表示されない | 同上 / 実機 | 合格 |
| G3 | 画面 | 勤務日画面の打刻ログで、旧データ(`null`)の行に「時刻指定」バッジは表示されない | 同上(`null`の行を含む)/ 実機 | 合格 |
| G4 | 画面 | 時刻指定の打刻を訂正した後の元の行には、「時刻指定」と「訂正済み」の両方が並んで表示される | `AttendanceDayPage.test.tsx`「shows 時刻指定 next to 訂正済み for a corrected punch recorded with a specified time」 | 合格 |
| G5 | 画面 | 打刻を訂正して作られた新しい行に「時刻指定」バッジが表示される | 実機(訂正で新行が`is_time_specified=true`)+ G1 | 合格 |
| G6 | 画面 | 勤怠参照画面(`AttendanceReferencePage`)の日次の打刻ログで、`true`の行だけに「時刻指定」バッジが表示され、`false`・`null`の行には表示されない | `AttendanceReferencePage.test.tsx`「shows the 時刻指定 badge only on punches recorded with a specified time in the daily record」 | 合格 |
| G7 | 画面 | 勤怠参照画面(`/admin/attendance`)の実画面で「時刻指定」バッジが表示される | 画面確認 | 未確認 |
| G8 | 画面 | 打刻の追加フォームと訂正フォームに「時刻を入力した打刻は『時刻指定』として記録されます。」の説明が表示される | `AttendanceDayPage.test.tsx`「explains that a punch entered with a time is recorded as 時刻指定 in the add form and the correction form」 | 合格 |
| G9 | 画面 | 勤務日画面の打刻ログの見た目(種別・時刻・入力元・「時刻指定」「訂正済み」の並び)が`assets/punch-row.txt`のモックと一致する | 実画面を撮影してモックと突合 | 未確認 |
| G10 | 画面 | Webの今日の打刻ボタンの画面(`TodayAttendancePanel`)に時刻入力欄は増えない(押した時刻で記録される) | 差分(`TodayAttendancePanel`に変更なし)| 合格 |
| G11 | 画面 | Storybookの勤務日画面に、時刻指定の打刻と押した時刻の打刻が混在する日のストーリーがあり、バッジが時刻指定の行だけに出る | Storybookの画面確認(`AttendanceDayPage.stories.tsx`)| 未確認 |
| G12 | 画面 | 日次画面から未来の時刻(現在+5分超)を入力して保存すると、「未来の時刻は指定できません。」が画面に表示され、打刻は追加されない | 画面確認 | 未確認 |

### API(入口ごとの値・応答)

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| P1 | API | `POST /attendance-punches`で記録した打刻は、行・`attendance_punch.recorded`イベント・応答のすべてで`is_time_specified=true`になる | `PunchTimeSpecifiedTest::test_a_punch_added_with_a_time_is_recorded_as_time_specified_and_the_declared_value_is_ignored` | 合格 |
| P2 | API | `POST /attendance-punches`に`is_time_specified=false`や`source`を送っても無視され、`true`で記録される | 同上 | 合格 |
| P3 | API | Webの出勤ボタン(`POST /attendance/clock-in`)の打刻は、行・イベントとも`is_time_specified=false`になる | `PunchTimeSpecifiedTest::test_a_web_clock_in_button_is_recorded_as_not_time_specified` / 実機(ボタン打刻はバッジが出ない)| 合格 |
| P4 | API | Webの休憩開始・休憩終了・退勤ボタンの打刻も`is_time_specified=false`になる(出勤と同じ`WebPunchDispatcher`を通る) | 個別のテストなし | 未確認 |
| P5 | API | 端末の打刻(`POST /device-punches`)は`is_time_specified=false`になる | `PunchTimeSpecifiedTest::test_a_device_punch_is_recorded_as_not_time_specified` | 合格 |
| P6 | API | 端末のオフライン再送(`is_offline=true`)の打刻は`is_time_specified=false`で、時刻が未来でも拒否されない | 個別のテストなし | 未確認 |
| P7 | API | 訂正(`PUT /attendance-punches/{id}`)で作られる新しい行は、行・`attendance_punch.corrected`イベント・応答のすべてで`is_time_specified=true`になる | `PunchTimeSpecifiedTest::test_a_correction_is_recorded_as_time_specified_in_the_new_row_and_the_event` / 実機 | 合格 |
| P8 | API | 訂正された元の行は`corrected`になり、`is_time_specified`は訂正前の値のまま変わらない | 同上 | 合格 |
| P9 | API | 訂正後の新しい行の`source`・`integration_id`は、訂正した操作の入力元になる(Webから訂正すれば`web`・`integration_id`なし。元の打刻の入力元は引き継がない) | `PunchInputSourceTest::test_a_correction_takes_the_source_and_integration_id_of_the_correcting_operation` / 実機(MCP訂正で`source=integration`)| 合格 |
| P10 | API | `recorded`・`corrected`イベントの`source`・`integrationId`が、入口(Web・連携)どおりに記録される | `PunchInputSourceTest::test_recorded_and_corrected_events_carry_the_integration_id_and_web_punches_carry_null` | 合格 |
| P11 | API | 打刻の削除(`DELETE /attendance-punches/{id}`)は行を物理削除せず、`status=deleted`として一覧に残る | `AttendancePunchCorrectionTest::test_corrected_and_deleted_punches_remain_visible_in_the_index_with_their_status` / 実機 | 合格 |
| P12 | API | 訂正・削除の後、矛盾なく組み立てられる場合は対象日の日次勤怠が再計算される | `AttendancePunchCorrectionTest::test_correcting_a_punch_resyncs_the_attendance_day_when_it_becomes_consistent`・`::test_deleting_a_duplicate_punch_resyncs_the_attendance_day` | 合格 |
| P13 | API | 打刻の一覧(`GET /attendance-punches`)の各行に`is_time_specified`(`true`/`false`/`null`)が含まれる | 実機(一覧の値でバッジの出し分けを確認)| 合格 |
| P14 | API | 日次の打刻が矛盾していても記録自体は成功し、日次勤怠への反映だけが条件付きになる(既存の挙動を変えない) | `AttendancePunchTest::test_inconsistent_punches_are_recorded_but_do_not_touch_the_attendance_day_calculation` | 合格 |
| P15 | API | `attendance_punches`に`is_time_specified`(nullable boolean)列が追加され、既存の行は`null`のまま壊れない | マイグレーション(全テストが`RefreshDatabase`で通過)| 合格 |
| P16 | API | OpenAPI(`POST`・`PUT`の説明、レスポンスの`is_time_specified`)が実装と一致する | OpenAPI生成物の確認 | 未確認 |
| P17 | API | 打刻を訂正した利用者(本人・管理者)が、訂正後の新しい行の`actor_user_id`に記録される | `PunchCorrectionActorTest::test_a_self_correction_records_the_employee_as_the_actor_of_the_new_row`・`::test_an_admin_correction_records_the_admin_as_the_actor_not_the_punch_owner`(依頼にない追加。下表参照)| 合格 |

### エラー・境界値

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| E1 | エラー | 時刻指定の打刻は、現在+5分ちょうどなら記録できる | `PunchTimeSpecifiedTest::test_a_punch_five_minutes_ahead_is_accepted_and_six_minutes_ahead_is_rejected` / `PunchFutureTimeRuleTest::test_exactly_five_minutes_ahead_is_accepted` | 合格 |
| E2 | エラー | 時刻指定の打刻は、現在+5分を1秒でも超えると422「未来の時刻は指定できません。」で拒否される | `PunchFutureTimeRuleTest::test_one_second_beyond_five_minutes_is_rejected_with_the_message` / `PunchTimeSpecifiedTest`(+6分)/ 実機(未来時刻422)| 合格 |
| E3 | エラー | 過去の時刻の指定は拒否されない | `PunchFutureTimeRuleTest::test_a_time_in_the_past_is_accepted` | 合格 |
| E4 | エラー | 未来かどうかはオフセットを考慮した絶対時刻で判定される(見かけの数字が早くても未来なら拒否、遅くても過去なら可) | `PunchTimeSpecifiedTest::test_the_future_check_compares_absolute_instants_across_offsets` / `PunchFutureTimeRuleTest::test_offsets_are_compared_as_absolute_instants`・`::test_a_wall_clock_number_that_looks_earlier_can_still_be_future`・`::test_a_wall_clock_number_that_looks_later_can_still_be_past` | 合格 |
| E5 | エラー | 未来時刻で拒否された打刻は記録されない(打刻の件数が増えない) | `PunchTimeSpecifiedTest::test_a_punch_five_minutes_ahead_is_accepted_and_six_minutes_ahead_is_rejected` | 合格 |
| E6 | エラー | 訂正後の時刻が未来(現在+5分超)だと422で拒否され、元の行は`active`のまま新しい行も作られない | `PunchTimeSpecifiedTest::test_a_correction_to_a_future_time_is_rejected_and_nothing_changes` | 合格 |
| E7 | エラー | 打刻ボタン(`/attendance/*`)には未来時刻の拒否は適用されない(押した瞬間のサーバー時刻で記録する) | 仕様上、時刻を受け取らないため対象外。専用テストなし | 未確認 |
| E8 | エラー | `POST /attendance-punches`で`punched_at`にオフセットが無いと検証エラーになる | `AttendancePunchTest::test_a_punch_without_an_offset_is_rejected` / 実機 | 合格 |
| E9 | エラー | `PUT /attendance-punches/{id}`で`punched_at`にオフセットが無いと検証エラーになる | 個別のテストなし | 未確認 |
| E10 | エラー | `PUT`で`reason`が無い、`DELETE`で`reason`が無い場合は検証エラーになる | backendの個別テストなし(MCP側はM16)| 未確認 |
| E11 | エラー | 既に訂正済みの打刻を訂正すると422になる | `AttendancePunchCorrectionTest::test_correcting_an_already_corrected_punch_is_rejected` | 合格 |
| E12 | エラー | 既に削除済みの打刻を再度削除すると422になる | `AttendancePunchCorrectionTest::test_deleting_an_already_deleted_punch_is_rejected` / 実機(再削除422)| 合格 |
| E13 | エラー | 削除済みの打刻を訂正すると422になる | 個別のテストなし | 未確認 |
| E14 | エラー | 月次が提出済み・承認済み以降の月では、打刻の訂正・削除が422で拒否され、元の打刻と日次勤怠は変わらない | `AttendancePunchCorrectionTest::test_punch_correction_and_deletion_are_blocked_once_the_months_month_is_approved` / 実機(提出済み月は訂正・削除422)| 合格 |
| E15 | エラー | 提出済み月への時刻指定の打刻の追加は記録されるが日次勤怠には反映されない | 個別のテストなし(MCP応答の案内文はM11)/ 実機未実施 | 未確認 |
| E16 | エラー | 二重出勤などの矛盾があっても、時刻指定の打刻の記録自体は成功する | `AttendancePunchTest::test_inconsistent_punches_are_recorded_but_do_not_touch_the_attendance_day_calculation` | 合格 |

### 権限

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| R1 | 権限 | 本人は自分の打刻を訂正・削除できる | `AttendancePunchCorrectionTest::test_correcting_a_punch_marks_the_original_as_corrected_and_appends_a_new_active_punch` / 実機 | 合格 |
| R2 | 権限 | 他人の打刻の訂正・削除は403になる | `AttendancePunchCorrectionTest::test_correcting_or_deleting_another_users_punch_requires_admin_role` / 実機(他人の打刻403)| 合格 |
| R3 | 権限 | 管理者は他人の打刻を訂正できる | 同上 | 合格 |
| R4 | 権限 | 管理者は他人の打刻を削除できる | 個別のテストなし(訂正のみ確認)| 未確認 |
| R5 | 権限 | 管理者による他人への打刻追加でも、未来時刻(現在+5分超)は拒否される | 個別のテストなし(同じHandlerを通る)| 未確認 |
| R6 | 権限 | `attendance:self:punch_correct`だけを持つ限定トークンで、自分の打刻の訂正・削除が403にならずできる | `PunchTimeSpecifiedTest::test_a_limited_token_with_punch_correct_can_correct_and_delete_its_own_punch` | 合格 |
| R7 | 権限 | `punch_correct`を持たない限定トークン(`attendance:self:read`・`attendance:self:clock`のみ等)では、`PUT`・`DELETE`が403になり、打刻は変わらない | `PunchTimeSpecifiedTest::test_a_limited_token_without_punch_correct_cannot_correct_or_delete_punches` | 合格 |
| R8 | 権限 | `attendance:self:clock`の限定トークンで、時刻指定の打刻(`POST /attendance-punches`)ができる | `ToolScopeCoverageTest::test_required_scopes_cover_the_backend_abilities_each_tool_calls` | 合格 |
| R9 | 権限 | `punch_correct`は更新系スコープとして扱われる | `McpNewScopesVerificationTest::test_the_punch_correction_and_the_decision_scopes_are_write_scopes_and_the_read_scope_is_not` | 合格 |
| R10 | 権限 | 未検証のMCPクライアントは`punch_correct`を許可範囲に選べない(「未検証のクライアントには更新系のスコープを許可できません」) | `McpNewScopesVerificationTest::test_an_unverified_client_cannot_select_the_decision_or_punch_correction_scope`・`integrationScopes.test.ts`「does not let an unverified client newly grant the write scopes, but allows the read scope」 | 合格 |
| R11 | 権限 | 同意画面・許可範囲に「自分の打刻を訂正・削除する」と表示される | `McpNewScopesVerificationTest::test_the_labels_are_described_for_the_consent_screen` / `integrationScopes.test.ts`「registers the punch-correct and approval scopes with the agreed labels」 | 合格 |
| R12 | 権限 | `attendance.update`権限または`attendance.entry`機能を持たない利用者は、`punch_correct`を許可範囲に選べない | 個別のテストなし(`McpLinkScopePolicy`の表への登録は S3 で確認)| 未確認 |

### MCP

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| M1 | MCP | `clock_in`で`punched_at`を省略すると、従来どおり`POST /attendance/clock-in`(サーバー時刻・`is_time_specified=false`)で記録される | `TimedPunchToolTest::test_without_punched_at_clock_in_is_recorded_at_the_server_time_as_before` | 合格 |
| M2 | MCP | 打刻4ツール(出勤・退勤・休憩開始・休憩終了)が任意の`punched_at`・`work_date`を受け取る | `TimedPunchToolTest::test_with_punched_at_clock_in_is_recorded_as_a_time_specified_punch_with_the_offset_date`・`::test_each_break_tool_sends_its_own_punch_type` | 合格 |
| M3 | MCP | `punched_at`を指定すると、`POST /attendance-punches`で時刻指定の打刻として記録され、`work_date`省略時は`punched_at`の日付になる | `TimedPunchToolTest::test_with_punched_at_clock_in_is_recorded_as_a_time_specified_punch_with_the_offset_date` / `RecordTimedPunchTest::test_the_work_date_defaults_to_the_date_part_of_the_time_as_written` / 実機 | 合格 |
| M4 | MCP | `work_date`を明示するとその値が送られる(日またぎの退勤など) | `TimedPunchToolTest::test_an_explicit_work_date_is_sent_as_given` / `RecordTimedPunchTest::test_an_explicit_work_date_wins` | 合格 |
| M5 | MCP | 休憩開始・休憩終了のツールが、それぞれ自分の打刻種別(`break_start`・`break_end`)で記録する | `TimedPunchToolTest::test_each_break_tool_sends_its_own_punch_type` | 合格 |
| M6 | MCP | `punched_at`にオフセットが無いと、backendを呼ばずにエラーになる | `TimedPunchToolTest::test_a_time_without_an_offset_is_rejected_before_calling_backend` / 実機(オフセット無し検証エラー)| 合格 |
| M7 | MCP | `work_date`だけを指定して`punched_at`を省略すると、backendを呼ばずにエラーになる | `TimedPunchToolTest::test_work_date_without_punched_at_is_rejected` | 合格 |
| M8 | MCP | `work_date`が`Y-m-d`でない場合は、backendを呼ばずにエラーになる | `TimedPunchToolTest::test_a_malformed_work_date_is_rejected` | 合格 |
| M9 | MCP | `attendance.entry`機能が無い会社で時刻指定すると、「利用できません・記録していません」の案内を返し、打刻は記録されない | `TimedPunchToolTest::test_a_company_without_attendance_entry_gets_a_notice_and_nothing_is_recorded` | 合格 |
| M10 | MCP | 同じ会社でも、`punched_at`を省略した打刻は従来どおり使える | `TimedPunchToolTest::test_without_punched_at_clock_in_still_works_for_a_company_without_attendance_entry` | 合格 |
| M11 | MCP | 時刻指定の打刻の応答に、「記録した。日次勤怠への反映は get_my_attendance_day で確認する(提出済みの月は反映されない)」が含まれる | `TimedPunchToolTest::test_with_punched_at_clock_in_is_recorded_as_a_time_specified_punch_with_the_offset_date` | 合格 |
| M12 | MCP | 打刻ツールの説明に「オフセット必須」と`get_my_profile`(タイムゾーンの調べ方)が書かれている | `TimedPunchToolTest::test_the_tool_descriptions_mention_the_offset_and_the_profile_timezone` | 合格 |
| M13 | MCP | 未来時刻の指定でbackendが返す422のメッセージ(「未来の時刻は指定できません。」)がそのまま返る | `TimedPunchToolTest::test_a_backend_refusal_for_a_future_time_is_returned_with_its_message` / 実機(未来時刻422)| 合格 |
| M14 | MCP | 時刻指定の打刻・訂正の成功が、MCP監査ログに実ツール名(`clock_in`・`correct_attendance_punch`)で記録される | `TimedPunchToolTest::test_with_punched_at_clock_in_is_recorded_as_a_time_specified_punch_with_the_offset_date`・`PunchCorrectionToolsTest::test_correct_puts_the_punch_type_time_and_reason_and_returns_the_backend_result` | 合格 |
| M15 | MCP | `delete_attendance_punch`の成功も、監査ログに実ツール名で記録される | 個別のテストなし | 未確認 |
| M16 | MCP | `correct_attendance_punch`が`PUT /attendance-punches/{id}`に`punch_type`・`punched_at`・`reason`を送り、backendの結果を返す | `PunchCorrectionToolsTest::test_correct_puts_the_punch_type_time_and_reason_and_returns_the_backend_result` / 実機(訂正で新行)| 合格 |
| M17 | MCP | `delete_attendance_punch`が`DELETE /attendance-punches/{id}`に`reason`を送り、`status=deleted`を返す | `PunchCorrectionToolsTest::test_delete_is_direct_and_sends_the_reason` / 実機 | 合格 |
| M18 | MCP | `punch_id`がUUIDでないと、訂正・削除とも、backendを呼ばずにエラーになる | `PunchCorrectionToolsTest::test_punch_id_must_be_a_uuid_and_nothing_is_sent` | 合格 |
| M19 | MCP | `reason`が無いと、訂正・削除とも、backendを呼ばずにエラーになる | `PunchCorrectionToolsTest::test_reason_is_required_for_both_tools` | 合格 |
| M20 | MCP | 訂正で`punched_at`にオフセットが無い、または`punch_type`が未知だと、backendを呼ばずにエラーになる | `PunchCorrectionToolsTest::test_correct_needs_an_offset_and_a_known_punch_type` | 合格 |
| M21 | MCP | 訂正済みの打刻の訂正など、backendが拒否した場合は、HTTP 422とbackendのメッセージが返る | `PunchCorrectionToolsTest::test_a_backend_refusal_is_returned_with_its_message` | 合格 |
| M22 | MCP | `attendance.entry`機能が無い会社では、訂正はエラー、削除はツールが一覧に出ず呼べない | `PunchCorrectionToolsTest::test_a_company_without_attendance_entry_cannot_correct_or_delete` | 合格 |
| M23 | MCP | `delete_attendance_punch`は直接公開(`IsDestructive`)、`correct_attendance_punch`は遅延ロード(注釈なし)になる | `PunchCorrectionToolsTest::test_delete_is_the_only_one_exposed_directly_and_it_is_marked_destructive` | 合格 |
| M24 | MCP | 訂正済み・削除済みの打刻のIDを渡すと422で拒否される(対象は`get_my_attendance_events`の`status=active`だけ) | E11・E12(backend)/ 実機(再削除422)| 合格 |
| M25 | MCP | MCPからの他人の打刻の訂正・削除は403になる | 実機(他人の打刻403)| 合格 |
| M26 | MCP | MCPからの提出済み月の打刻の訂正・削除は422になる | 実機(提出済み月は訂正削除422)| 合格 |
| M27 | MCP | `punch_correct`だけを持つトークンで`delete_attendance_punch`が403にならず実行できる | `PunchCorrectionToolsTest::test_a_token_with_only_the_punch_correct_scope_is_not_refused_with_403` | 合格 |
| M28 | MCP | `punch_correct`を持たないトークンでは、訂正・削除のツールが見えず、呼んでもbackendに送られない | `PunchCorrectionToolsTest::test_a_token_without_the_punch_correct_scope_does_not_see_or_call_them` | 合格 |
| M29 | MCP | `delete_attendance_punch`のツール説明に、`reason`は利用者の言葉を使い、AIが作らないことが書かれている | ツール説明の確認(現状は「利用者の指示時のみ。punch_idは…(active)」で`reason`の記載なし) | 不合格 |
| M30 | MCP | `correct_attendance_punch`のツール説明に、`status=active`だけが対象であること・`reason`は利用者の言葉であること・`punched_at`のオフセット必須が書かれている | ツール説明の確認(コードでは記載を確認。テストなし) | 未確認 |
| M31 | MCP | `tools/list`の直接公開は業務ツール10個+`search_tools`・`execute_tools`の12個で、`correct_attendance_punch`は含まれない | `ProtocolTest`(12個)/ `LazyLoadingTest::test_tools_list_has_only_the_direct_tools`・`::test_every_registered_tool_is_listed_directly_or_deferred` | 合格 |
| M32 | MCP | `tools/list`のサイズが上限(5280バイト)を超えない | `LazyLoadingTest::test_tools_list_stays_under_the_absolute_byte_limit`・`::test_tools_list_json_is_at_most_40_percent_of_the_full_list` | 合格 |
| M33 | MCP | 全ツールに注釈があり、破壊的なもの(`delete_attendance_punch`を含む)が破壊的と印付けされる | `LazyLoadingTest::test_every_tool_has_annotations_and_the_destructive_ones_are_marked`・`::test_destructive_tools_are_exposed_directly_and_never_deferred` | 合格 |

### データ(スコープの全登録箇所・契約)

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| S1 | データ | `attendance:self:punch_correct`が`IntegrationScopeType`のカタログに登録されている | `McpNewScopesVerificationTest::test_the_three_new_scopes_are_in_the_catalog` | 合格 |
| S2 | データ | `mcp/config/mcp.php`のスコープ表に「自分の打刻を訂正・削除する」が登録されている | `McpScopeConfigTest::test_the_punch_leave_and_approval_scopes_have_the_agreed_labels` | 合格 |
| S3 | データ | `McpLinkScopePolicy`の4表(更新系・権限・機能・表示名)に`punch_correct`が登録されている | `McpLinkScopePolicyCoverageTest::test_every_catalog_scope_has_a_label`・`::test_every_catalog_scope_is_either_required_or_explicitly_unrequired` / `McpNewScopesVerificationTest`(更新系・表示名)| 合格 |
| S4 | データ | backend・mcp・frontendのスコープ名と表示名が一致している | `McpScopeCatalogMatchesTest::test_the_mcp_scope_keys_match_the_backend_catalog`・`::test_the_unified_table_covers_exactly_the_backend_catalog`・`::test_the_backend_labels_match_the_unified_table`・`::test_the_mcp_config_labels_match_the_unified_table`・`::test_the_frontend_labels_match_the_unified_table`・`::test_the_backend_mcp_and_frontend_labels_are_identical_to_each_other` | 合格 |
| S5 | データ | フロントの許可範囲(`integrationScopes.ts`)に`punch_correct`が、出退勤の次の位置に、更新系として登録されている | `integrationScopes.test.ts`「keeps the new scopes in their group order」「classifies punch-correct and approval decide as write scopes…」 | 合格 |
| S6 | データ | フロントのAPI型(`types.ts`)に`attendance:self:punch_correct`と`is_time_specified: boolean \| null`が定義され、型チェックが通る | `tsc`(型チェック)| 未確認 |
| S7 | データ | 全MCPツールがスコープ監査表(`ToolScopeCoverageTest`)に載り、呼ぶルートのabilityを必要スコープが満たす | `ToolScopeCoverageTest::test_every_tool_is_listed_in_the_audit_table`・`::test_no_call_has_a_null_ability`・`::test_required_scopes_cover_the_backend_abilities_each_tool_calls` | 合格 |
| S8 | データ | 打刻4ツール・訂正・削除の宣言(Feature・権限)が呼ぶルートと一致する(打刻4ツールの`attendance.entry`は実行時に確認する例外として記録) | `ToolRouteRequirementsTest::test_every_registered_tool_is_in_the_route_table`・`::test_declared_features_are_the_union_of_the_routes_features`・`::test_declared_permissions_are_the_union_of_the_routes_permission_heads`・`::test_a_tool_without_backend_routes_declares_no_feature_or_permission` | 合格 |
| S9 | データ | 契約フィクスチャ(`tool_route_requirements.json`)が再生成され、表の全ルートが含まれる | `ToolRouteRequirementsTest::test_every_route_in_the_table_exists_in_the_contract_fixture` / `McpContractTest::test_tool_route_requirements` | 合格 |
| S10 | データ | `PUT`・`DELETE /attendance-punches/{id}`に`ability:attendance:self:punch_correct`のルートが付いている | R6・R7 | 合格 |

### 過去データ(運用コマンド `attendance:backfill-punch-time-specified`)

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| H1 | 過去データ | `isTimeSpecified`の無い旧イベントをリビルドすると、すべての打刻が`is_time_specified=null`になる | `BackfillAttendancePunchTimeSpecifiedCommandTest::test_the_legacy_events_rebuild_to_null_for_every_punch` | 合格 |
| H2 | 過去データ | 試し実行は対象の計画を表示するだけで、イベント・打刻の内容を変えず、バックアップ表も作らない | `BackfillAttendancePunchTimeSpecifiedCommandTest::test_the_dry_run_prints_the_plan_and_changes_nothing` | 合格 |
| H3 | 過去データ | 本実行で、過去の`attendance_punch.corrected`が`isTimeSpecified=true`になり、その行が`true`になる | `BackfillAttendancePunchTimeSpecifiedCommandTest::test_the_execution_sets_the_flags_by_the_rules_and_a_later_rebuild_gives_the_same_result` | 合格 |
| H4 | 過去データ | 本実行で、`source`が`device:*`・`integration*`の`recorded`が`false`になる | 同上 | 合格 |
| H5 | 過去データ | 本実行で、`source=system`の旧`recorded`が`false`になる | 個別のテストなし(現行コードに`system`の書き手は無い)| 未確認 |
| H6 | 過去データ | `source=web`の`recorded`は、`punched_at`の秒以下が全て0なら`true`、0でなければ`false`になる(境界: 0秒ちょうど=`true`、1秒=`false`) | 要実装(現行は`null`のままにする実装=不合格相当)。`BackfillAttendancePunchTimeSpecifiedCommandTest`を更新 | 未確認 |
| H7 | 過去データ | 旧い自由記述の`source`(`mobile`等)の`recorded`は推測せず`null`のままになる | `BackfillAttendancePunchTimeSpecifiedCommandTest::test_the_execution_sets_the_flags_by_the_rules_and_a_later_rebuild_gives_the_same_result` | 合格 |
| H8 | 過去データ | 本実行の後にリビルドしても、`is_time_specified`の結果が変わらない | 同上 | 合格 |
| H9 | 過去データ | 2回目の実行は「対象なし」で何も変えず、バックアップ表も増やさない | `BackfillAttendancePunchTimeSpecifiedCommandTest::test_running_it_again_changes_nothing` | 合格 |
| H10 | 過去データ | 本実行は、バックアップ表と補正ログ(`stored_event_corrections`)に修正前の内容を残す | `BackfillAttendancePunchTimeSpecifiedCommandTest::test_the_execution_sets_the_flags_by_the_rules_and_a_later_rebuild_gives_the_same_result` | 合格 |
| H11 | 過去データ | 作り直しで`attendance_punches`以外のテーブルや打刻の他の列が変わる場合は、例外で止まり作り直しは戻る | 異常系のテストなし(正常系の検証通過のみ。コードに検証あり)| 未確認 |
| H12 | 過去データ | 旧い訂正行(`actor_user_id`が`null`)を含む実データでも、作り直しの検証が通り、本実行が止まる(`actor_user_id`の変化を許容)ことがない | 旧訂正行を含むテスト(要追加) | 未確認 |
| H13 | 過去データ | イベントのpayloadが読めない場合は、何も書き換えず「問題があるため止めました」で終わる | 個別のテストなし | 未確認 |
| H14 | 過去データ | 過去の訂正行の`source`・`integration_id`は書き換えない(過去の事実として残す) | `BackfillAttendancePunchTimeSpecifiedCommandTest`(本実行の検証で他の列が変わらないことを確認)| 合格 |

### 運用

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| O1 | 運用 | `attendance:backfill-punch-time-specified`が管理画面の運用コマンドとして登録され、CLIだけにならない | `BackfillAttendancePunchTimeSpecifiedCommandTest::test_the_command_is_an_admin_executable_maintenance_command` / `AdminCommandTest`(登録一覧)| 合格 |
| O2 | 運用 | このコマンドの実行中はメンテナンス扱い(他のリビルド・運用コマンドと排他)になる | 同上(`MAINTENANCE_COMMANDS`への登録)| 合格 |
| O3 | 運用 | 他のリビルドが実行中のとき、このコマンドは開始されずエラーメッセージが出る | 個別のテストなし | 未確認 |
| O4 | 運用 | 管理画面の運用コマンドの画面から、試し実行と本実行ができる | 管理画面の画面確認 | 未確認 |
| O5 | 運用 | 本番で、試し実行 → 本実行 → 2回目の試し実行が「対象なし」になる | 本番での実行(ユーザーの許可後)| 未確認 |

### 文書

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| W1 | 文書 | `docs/16-database-schema.md`に`is_time_specified`列の定義(`true`/`false`/`null`の意味)がある | 差分 | 合格 |
| W2 | 文書 | `docs/17-events.md`に`recorded`・`corrected`の`isTimeSpecified`と、訂正行の入力元の変更がある | 差分 | 合格 |
| W3 | 文書 | `docs/07-usecases-attendance.md`のUC-A012〜A014に、区別・入口別の値・未来時刻の拒否・過去データの扱い・訂正行の入力元がある | 差分 | 合格 |
| W4 | 文書 | `docs/25-usecases-integrations-mcp.md`に、新スコープ・時刻指定・訂正/削除ツール・直接公開の一覧がある | 差分 | 合格 |
| W5 | 文書 | `mcp/README.md`に時刻指定の打刻と訂正・削除の説明がある | 差分 | 合格 |
| W6 | 文書 | `docs/27-release-runbook.md`に、運用コマンドのリリース手順(3.19)がある | 差分 | 合格 |
| W7 | 文書 | `docs/changesets/README.md`の索引にこの変更セットがある | 差分 | 合格 |
| W8 | 文書 | OpenAPI(生成物)に`is_time_specified`と、`POST`・`PUT`の説明が反映されている | OpenAPI生成・確認 | 未確認 |

## 依頼にない追加

ユーザーが明示的に依頼していないが、実装・仕様に含まれているもの。すべて「ユーザー承認」は未承認。

| 項目 | なぜ入れたか | なくした場合の影響 | ユーザー承認 |
|---|---|---|---|
| 運用コマンド `attendance:backfill-punch-time-specified`(管理画面登録・排他・バックアップ・補正ログ・リリース手順 docs/27 3.19・テスト) | 原則2(旧データは過去イベントを作り直す)に従い、過去の訂正=true・端末/連携=false を反映するため | 過去の訂正行・端末/連携の行は`null`のまま。バッジは出ないだけで誤表示にはならないが、原則2の「決められる事実は過去へ反映する」から外れる(H1〜H14・O1〜O5が不要になる) | 承認済み(2026-12-24「記録済みの打刻にバッジをつけて欲しい」。web打刻は秒以下が0かで判定) |
| 新スコープ `attendance:self:punch_correct`(カタログ・`McpLinkScopePolicy`4表・同意画面の表示名・フロントの許可範囲・`PUT`/`DELETE`のabilityミドルウェア・契約フィクスチャ) | 限定トークンで訂正・削除を許す/許さないを分けるため(`attendance:self:clock`では足りない) | 訂正・削除は`clock`スコープに混ざるか、MCPから使えない。R6〜R12・S1〜S10の一部が不要になる | 未承認 |
| 未来時刻の拒否(現在+5分まで許容。422「未来の時刻は指定できません。」)。MCPだけでなく、Webの日次画面・管理者の代理追加・訂正にも適用される | 打刻漏れの後入力での誤入力防止 | Webの日次画面などで、これまで入力できた未来時刻の打刻が拒否される挙動変更になる。なくせば拒否されなくなる(E1〜E6・G12が不要になる) | 未承認 |
| 訂正後の行の入力元(`source`・`integration_id`)を、元の行の引き継ぎから「訂正した操作の入力元」へ変更(原則11の運用改定) | `is_time_specified=true`の行が`device:*`のままになる矛盾を避けるため | 訂正行が元の入力元のままになり、時刻指定(true)と入力元(端末など)が矛盾する(P9・P10が不要になる) | 未承認 |
| 訂正後の行の`actor_user_id`を訂正した利用者にする(`PunchCorrectionActorTest`)。spec.mdに記載なし | 打刻追加(`RecordAttendancePunch`)と同じ流儀にそろえるため | 訂正行の`actor_user_id`は`null`のまま(P17が不要になる)。なお過去の訂正行は、リビルドで`actor_user_id`が変わる懸念がある(H12) | 承認済み(2026-12-24「監査の役に立つので記録に残してください」) |
| ツール説明・引数説明の圧縮(打刻4ツール、`delete_attendance_day_draft`、`submit_monthly_attendance`、`list_approver_candidates`の引数) | `tools/list`のサイズ上限内に収めるため | 上限を超えてテストが落ちる(上限の引き上げか、他の削減が必要)。説明の情報量は減っている | 未承認 |
| `tools/list`の直接公開を増やし(`delete_attendance_punch`を追加し、承認と合わせて12個)、上限バイトを4538から5280へ引き上げ | 削除は破壊的操作なので遅延ロードに置かず直接公開するため | 削除ツールが遅延ロードになり、破壊的操作は直接公開の方針から外れる | 未承認 |
| MCPの時刻指定に`attendance.entry`機能を要求し、無い会社では案内を返す(宣言は`attendance.clock`のまま。契約テストの例外表`FEATURES_CHECKED_IN_RUN`) | `POST /attendance-punches`が`attendance.entry`を要求するため、呼ぶ前に案内するため | 該当会社では時刻指定がbackendの403で失敗する(M9・M10が不要になる) | 未承認 |
| MCPの打刻4ツールに`work_date`引数を追加(省略時は`punched_at`の日付) | 日またぎの退勤を前日の勤務日に記録できるようにするため | 日またぎの打刻を正しい勤務日に入れられない(M4・M7・M8が不要になる) | 未承認 |
| 旧い自由記述の`source`(`mobile`・`ic_card`等)を`null`のまま扱う追加ルール(specは`web`以外の`device:*`・`system`・`integration*`のみ`false`と規定) | 端末経路では書かれない値を推測で`false`にしないため | 該当行が`false`になり、時刻指定かどうか不明な行が「押した時刻」として扱われる(H7が不要になる) | 未承認 |
| 入力フォームの説明文「時刻を入力した打刻は『時刻指定』として記録されます。」 | 利用者にバッジの意味を伝えるため(specの決定5) | 画面上で入力と「時刻指定」の関係が分からない(G8が不要になる) | 未承認 |
| 打刻4ツールの共通基底`ClockPunchBase`・`RecordTimedPunch`の新設(内部構造)、テスト基盤(`RecordsBackendCalls`等)の追加、`AttendancePunchTest`の基準時刻の固定 | 時刻指定の分岐を重複なく実装し、未来時刻の拒否で既存テストが落ちないようにするため | 4ツールに分岐が重複する。既存テストが未来時刻で落ちる | 未承認 |
| `RegisterIntegrationHandler`・`IntegrationScopeChangePolicy`での、発行者の権限・Featureの範囲外のスコープの拒否(登録時・拡大時)。spec.mdに記載なし | 許可画面と同じ判定を発行時にもそろえるため(どの変更セットの依頼かは要確認) | 権限のない利用者が`punch_correct`などを個人トークンに付けられる | 未承認(本変更セットか他の変更セット由来かの確認が必要) |
| `mcp/CLAUDE.md`の1行修正(ツール個数の記述) | 直接公開の増加に合わせて記述を直すため | 記述が実装とずれる | 未承認 |

## 決めてほしいこと

| # | 内容 | 選択肢 | 推奨 |
|---|---|---|---|
| 1 | 運用コマンド `attendance:backfill-punch-time-specified` を残すか | A. 残す(原則2に従い、過去の訂正=true・端末/連携=false を反映。本番の実行は別途ユーザーの許可を得る)/ B. 削除し、過去の打刻は全て`null`(バッジなし)のままとする(specの決定3と、受け入れ条件H1〜H14・O1〜O5を書き換える) | A。原則2が「決められる事実は過去へ反映する」と定めているため。ただしこの変更セットで合意してから本番に使う |
| 2 | 訂正行の`actor_user_id`の追加(spec外)を残すか。過去の訂正行は`actor_user_id`が`null`で、リビルドすると値が入り、運用コマンドの検証(「他の列が変わらない」)で止まる懸念がある(H12。テストは新コードで作った訂正行しか使っておらず、検出できていない) | A. 取り下げる(この変更セットの対象外にする)/ B. 残し、過去の訂正行の`actor_user_id`も作り直し対象にして検証から除く | A。依頼にない追加であり、過去データへの影響が未検証のため |
| 3 | `delete_attendance_punch`のツール説明に「`reason`は利用者の言葉。AIが作らない」を足す(M29の不合格の解消) | A. 足す(`tools/list`が上限5280バイトに収まるか確認)/ B. specの「ツール説明に明記」を削除する | A。specの決定8のとおり。上限に収まらなければ他の説明を詰める |
| 4 | 未来時刻の拒否(現在+5分まで許容)を、Webの日次画面・管理者の代理追加・訂正にも適用するか | A. 現状のまま適用する / B. MCP経由だけに適用する / C. 取り下げる | A。入力元ごとに挙動が違うと誤入力防止にならないため。許容5分でよいかの確認も必要 |
| 5 | 訂正後の行の入力元を「訂正した操作」にする改定(原則11の運用の変更) | A. 改定する / B. 従来どおり元の行を引き継ぎ、`is_time_specified=true`との矛盾は許容する | A。`true`の行が`device:*`になる矛盾を避けられる |
| 6 | 新スコープ`punch_correct`を別スコープとして追加するか | A. 別スコープ(`clock`だけのトークンで削除されない)/ B. 既存の`attendance:self:clock`に含める | A。更新系の破壊的操作は別の許可として分けるため |
| 7 | `tools/list`の上限を4538→5280バイトへ引き上げ、ツール説明を圧縮した件 | A. 容認する / B. 直接公開を増やさず、削除も遅延ロードにして上限を戻す | A。ただし破壊的操作の直接公開が方針のため、B は方針を変えることになる |
| 8 | 未確認の項目をいつ確かめるか(G7・G9・G11・G12・E15・O4・O5・W8ほか) | A. この変更セットの完了前に実機で確認する / B. 一部(O5の本番実行など)はリリース後に確認する | A(G7・G9・G12・E15)。O5は本番の許可後 |
| 9 | 「依頼にない追加」表のうち、`RegisterIntegrationHandler`・`IntegrationScopeChangePolicy`の変更がどの変更セットの依頼か | 本変更セット由来なら承認を取る。他の変更セット(`mcp-approvals`等)なら、そちらの受け入れ条件へ移す | 由来を確認してから決める |


## 2026-12-24 ユーザー回答による更新(未反映の条件)

- 未来時刻の拒否(E1〜E6・E7・G12・R5・M13・「依頼にない追加」の未来時刻の行・決めてほしいこと4)は**取り下げ**。実装を削除する(要実装)。
- 訂正・削除の`reason`は任意にする(E10・M19を「無くても成功する」に変更。要実装)。ツール説明に「AIが推測・作文して入れない」旨を書く(M29=この記載)。
- 判定にミリ秒を含める(H6)。
- ツール一覧の上限引き上げ(4538→5280バイト)は承認(決めてほしいこと7)。
