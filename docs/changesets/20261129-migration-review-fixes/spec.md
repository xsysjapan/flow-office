# migration-review-fixes(PR レビューで見つかった、本番の移行が最後まで実行できない不具合の修正)

ステータス: 完了

## 変更要望と決定
- ユーザー依頼(2026-11-29)「PR 全体のレビューをお願いします」の結果、移行・補正のコードに、本番の今の状態では移行を最後まで実行できない不具合が3件(高)見つかった。修正する(不具合修正。原因・方針・影響範囲・テストを書く)。

## 原因・修正方針

### 高1: 移行どうしの `rebuild` の拒否が互いを塞ぐ(デッドロック)→ 移行を1本の「リリース移行」にまとめる
- 原因: どの移行も作り直し(全イベントの再生)を含む。真偽値の移行の作り直しは、利用者の設定値が未補正だと例外になる(`UserProjector:29`・`UserManagementProjector:52`。コマンドの入口でも拒否している)。逆に、決定性の移行(一括操作+利用者)の作り直しは、旧項目名の真偽値のイベントが残っていると `Failed to unserialize`(例: `GroupTypeCreated`)で失敗する。つまり2つの作り直しが互いの完了を待つ関係で、`preservedTables` の規則の問題ではない(別々に実行できる順序が存在しない。以前の docs/27 が中間版を挟んでいたのはこのため)。さらに、新しい3つ(付与ルール・Drafted・種別)は旧項目名のイベントが残っていると再生に失敗し、旧来の4つは `$handled` 空で `rebuild` を呼ぶので新しい3つの保留で拒否される。真偽値の試し実行は作り直しの前に return する(`BooleanPropertyMigrator:70`)ので、試し実行は通っても本実行で拒否され、バックアップ表だけが残る。
- 選択肢: (a') 1本・1トランザクション・作り直し1回/ (a) 1本・ステップごとにトランザクション(真偽値と決定性を1ステップにまとめる必要)/ (b) 7つ別々のまま `rebuild` の拒否・保持・検証の規則を変える(コード変更が最大、作り直しが約10回、誤操作しやすい)/ (c) 段階配備(中間版を3〜4回。運用負荷大、中間版にテストが無い)。
- **決定(ユーザーの回答 2026-11-29: 1本のリリース移行にまとめる)**: (a')。運用コマンド `events:migrate-release`(`#[AdminExecutable]`、試し実行が既定、`--execute`、`MAINTENANCE_COMMANDS` 登録)を1本作り、**1つのトランザクションの中で** 全段の計画と書き換えを順に行う → 作り直しを**1回だけ**行う → 全段の検証を合わせて行う(`RebuildDeterminismMigrator` が2つの移行で使っている形: 計画 → 両方の書き換え → 1回の作り直し → 両方の検証。`RebuildDeterminismMigrator:252-254,320-332`)。失敗すれば全て戻る。冪等(本実行の後は全検出器が0なので「対象なし」)。理由: 相互依存・再生の回数が2回(試し実行1・本実行1)で済む・失敗時に中途半端な状態が無い・本番の許可が1回で済む。
- 構成:
  - トランザクションの中の段の順序: (1) 真偽値(旧項目名のキーの改名だけ)→(2) 一括操作の対象ID+利用者の設定値(決定性。計画は作り直し前のライブの ReadModel(users・calendar_bulk_operation_targets 等)から作る。最後の作り直しまで ReadModel は変わらないので成り立つ)→(3) Drafted のバックオフィス設定の補完 →(4) 付与ルール+特別休暇の種別(`stored_events` の番号の振り直しを**1回にまとめる**。両方の新しいイベントを1回の `place()` に渡し、`remapPayload` を合成する。種別の移行は Drafted の `formData` も書き換えるので Drafted の補完の後)。
  - 作り直しには6つの検出器をすべて処理対象として渡す(保持する表は空になり、Drafted が非破壊のために拒否される問題も起きない)。
  - 検証は各段の許可する表の和+`ReleaseReadModelChanges`(新規。表 => 検査の種類): `empty_before`(このリリースで新設した派生テーブル9つ=休暇3種の日の子テーブル・対応表5つ(経費・振替休日・月次勤怠・確定取消依頼・備品。バックオフィスの設定表と備品の対応表を含め、`git diff --name-only origin/main...HEAD -- backend/database/migrations` で新設の表を全部洗う)は、作り直し前が0行なら変わってよい)/ `id_only`(`company_calendar_day_sources`。高2の修正で行IDの作り方が変わるので、行IDの列以外が一致すること)/ `declared`(docs/27 3.11 の手順2で変わると書かれている休暇ビュー・出勤率の表。件数の突き合わせ)。この和の外で変わった表があれば失敗にする。`ReleaseReadModelChanges` と migration の新設の表の一覧を突き合わせるテストを置く。`special_leave_grant_rules` は付与ルールと種別の両方の検証対象なので、付与ルールの期待値を種別の対応表で読み替える(`GrantRuleSignatures` に対応表を渡す)。`workflow_requests` は種別の移行の検証対象に加える(高3)。
  - 実行前: `snapshots` の行と付与予定の判定の実行中を検査する。本実行はトランザクションの前に `stored_events`+`stored_event_corrections` の全件のバックアップ表を1つ作る(部分的な写し3つを1つにまとめる。補正ログに写しが無い問題も解消)。拒否のたびにバックアップ表が残らないよう、検出器・事前条件の検査(旧来の保留が事前に解消できない状態など)をバックアップ作成より先に行う。
  - 試し実行は全段を通して(書き換え → 作り直し → 検証)ロールバックする(本実行と同じ時間+ロールバック。再生は1回)。MySQL では試し実行でも AUTO_INCREMENT が進む。
  - 7つの既存コマンドは、管理画面の運用コマンドから外す(`AdminExecutable` を外す)。コマンド自体は残し、他の保留が陽性なら `events:migrate-release` を案内して拒否する(誤操作の防止)。`CorrectionPendingService` と各検出器の拒否文言も `events:migrate-release` の案内に揃える。各 Migrator は段ごとの口(plan・summarize・assertExecutable・rewrite・verify)に分け、今の単独の `migrate()` はテストのために残してよい。
  - `RebuildBlockers` に6つの検出器を登録する(高1の一本化。通常の作り直しの拒否と処理対象の一覧に使う。`preservedTables` の規則は変えない)。
  - 予備案: 本番の複製(MySQL)で1トランザクションが通らない場合は2段に分ける(T1: 真偽値+決定性+Drafted を書き換えて作り直す(付与ルール・種別の表は保持)。T2: 付与ルール+種別を1回の振り直しで行い作り直す。2回目は検出器を見て T1 を飛ばす)。切り替えはリハーサルの結果を見て決める(コードは本変更では1段のみ)。
- 未確定・要確認(ユーザー確認事項): XSERVER の MySQL で `max_binlog_cache_size` 等の変更と数時間の CLI プロセスが可能か(不可なら最初から2段にする)/ メンテナンスの窓の長さ(ダンプ+再生2回+ロールバック)と補正待ち(全API 503・打刻不可)の許容時間 / 配備の区間だけ `php artisan down` を使う承認 / `declared` の表の検証を件数の突き合わせに留めてよいか / 配備前に旧コードで作り直しの試し実行(既存のずれの基準)と本番複製のリハーサルを必須にすること。これらは docs/27 の手順に書き、本番の実行前にユーザーに確認する。
- テスト: 本番相当の複合状態(旧項目名の真偽値・利用者の設定値・一括操作・決定性・付与ルールの行にイベント無し・特別休暇の種別が旧形式・起票・祝日同期(dayChanges つき)・特別休暇の申請の起票イベントがすべて旧形式、新設の派生表が空)から: 試し実行で何も変わらない/本実行が通る/2回目は「対象なし」/その後の `read-models:rebuild --dry-run` が変更0/最終段に失敗を注入すると全て戻る/許可の外の表のずれで失敗する/新設の表が埋まる/拒否時にバックアップ表が残らない。

### 高2: 番号の振り直しで祝日同期の行IDが変わり、検証が必ず失敗する(段階1: 先に実装する独立した修正)
- 原因: `StoredEventBackfillMigrator::rewriteStoredEvents` は `stored_events.id` を振り直す。一方 `HolidayCalendarSourceProjector:91,121-125` は `company_calendar_day_sources.id` を `uuid5(…|storedEventId|出現順)` で作るため、振り直しで番号が変わると作り直しでUUID主キーが変わり、`company_calendar_day_sources` が「変わった表」になる。付与ルール・特別休暇の種別の移行は「他の表が変わった」と判定して必ず失敗して戻る(本番では付与ルール・種別の作成時刻が古く、ほぼ全行が振り直し対象。祝日同期が1回でもあれば移行できない)。原則2(連番に依存しない)にも反する。
- 方針: `HolidayCalendarSourceProjector` の行IDの鍵を `stored_events.id` から外し、既にフォールバックとして実装済みの `sourceId#aggregateVersion` 等の番号に依存しない鍵にする(出現順は同じ集約・同じ版の中での順にする)。この変更による既存の行IDの変化は、リリース移行の作り直しで一度だけ置き換わる(その旨を docs/27 に書く)。各移行の検証は、この表が振り直しの前後で変わらないことを確かめる(鍵が番号に依存しなくなるため変わらない)。

### 高3: 特別休暇の種別の移行の検証が `workflow_requests` の変化を許さない
- 原因: 種別の移行は起票イベント(`workflow_request.drafted`)の `formData.special_leave_type_id` を読み替える(`SpecialLeaveTypeReferences:76-84`)。この値は `WorkflowRequestProjector:31` が `workflow_requests.form_data` に書くが、`SpecialLeaveTypeSignatures::TABLES` に `workflow_requests` が無く、特別休暇の申請が1件でもあれば「種別以外の表が変わりました: workflow_requests」で移行が失敗する。
- 方針: `workflow_requests` を検証の対象に加え、`form_data` の特別休暇の種別IDだけが期待どおり(旧ID→uuid5)に変わり、ほかの列・行が変わらないことを確かめる。

## 中の修正(同じ変更で行う)
- 中1: `StoredEventBackfillMigrator::remapCorrectionLog` が `operation=delete` の補正ログ(削除済みの番号)を付け替えず、無関係のイベントを指す・一意制約違反になる。**削除ログがあれば移行を中止して報告する**(止める)。
- 中2: `CorrectionPendingService::detect()` が全APIリクエスト・スケジューラから60秒ごとに全件走査を再計算する。**全検出器が0になったら「完了」を永続化して以後は走査しない**(新しい保留が生まれうる状況=移行コマンドの実行や配備後は、再判定できるよう永続化の記録を消す手段を用意する。設計は実装時に決めて spec 「実装結果」に書く)、および `Cache::lock` で再計算を1つに絞る。例外時の挙動(走査が失敗したら補正待ちとして止める=安全側にするか)を決めて docs/27 に書く。
- 中3: docs/27 3.12・3.14 に、本番複製でのリハーサルと計測(`max_binlog_cache_size`・所要時間・ピークメモリ。3.8 のリハーサルの手順を参照)を足す。

## 低(同じ変更で行う分)
- `projections:rebuild` に `RebuildBlockers` の検査を足す(docs/27 の「作り直しは拒否」と合わせる)。
- 付与表(通常・比例)の版の番号は、移行で既にその集約のイベントがある場合は次の版から振る(無ければ1から)。
- docs/27 に: 番号の振り直しの後は 3.8 のバックアップ表の戻し方(`RENAME TABLE`)を使うとそれ以降のイベントを失う旨の注記。MySQL 8 の AUTO_INCREMENT は試し実行でも進む旨の注記。
- 他の低(同じ秒の参照・id 順と発生時刻の順のずれ)は記録のみ。

## テスト(原則16: 本番相当の複合状態を流す)
- 本番相当の状態(旧項目名の真偽値・利用者の設定値・一括操作・決定性・付与ルールの行にイベント無し・特別休暇の種別・起票・祝日同期・特別休暇の申請の起票イベントがすべて旧形式)を作り、**全移行を定義した順に実行して最後まで通り、`read-models:rebuild` が拒否されなくなり、最終状態が(順序を変えても許される範囲で)同じ**になるシナリオテスト。順序を誤った場合(新しい3つを旧来より先に)は案内つきで中止し、何も変えないこと。
- 番号の振り直し+祝日同期(dayChanges つき)の組み合わせ、起票イベントの特別休暇の種別ID(`workflow_requests` の検証)、削除の補正ログがあれば中止、真偽値の試し実行と本実行の拒否の対称、検出器の完了の永続化・再判定。

## 受け入れ条件
- 本番相当の状態から、`events:migrate-release` 1回(試し実行→本実行)で補正待ちが解ける。
- backend 全件 failed 0。

## 対象外
- MySQL 実機でのリハーサル(環境が無い。docs/27 に手順を書く)

## ドキュメントへの影響
- docs/27(統合手順 3.15 を足し、3.8・3.11〜3.14 から参照する。実行は `events:migrate-release` 1本の前提で書く。3.12・3.14 の追記・注記、戻し方は「配備前のDBダンプの復元+`current` を前のリリースへ」に統一、補正待ちの完了の永続化、日次バッチの時間帯(00:00・02:30〜03:00・毎月1日03:00)の注意、補正待ち中に実行しない運用コマンドの一覧)、必要なら docs/03 3.10

## 検証方法
- backend: `DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress` 全件(JSON の failed 0)

## 実装結果
- 段階1(コミット b4a47dcb): `HolidayCalendarSourceProjector` の行IDの鍵を `sourceId#aggregateRootVersion` に(番号の振り直しで変わらない)/ 削除の補正ログがあれば番号の振り直しを行う移行を中止(`StoredEventBackfillMigrator::assertNoDeleteCorrections`)/ 補正待ち判定: 全検出器が0なら完了を `Cache::forever`(検出器一覧の版つき)で永続化・`Cache::lock` で再計算を1つに絞る・`correction-pending:recheck`・走査の例外時は止めない(全APIを503にしないため。旧形式の行による誤った作り直しは `RebuildBlockers` が別に拒否)/ `projections:rebuild` は保留で拒否、勤怠計算Projection再構築は旧項目名の真偽値の保留だけ拒否(他の表を読まないため)/ 付与表の版の番号は既存の版の次から。
- 段階2(コミット 4a073416・61a2af45): 運用コマンド `events:migrate-release`(1トランザクション・作り直し1回・全段の検証の和。段の順序: 真偽値 → 一括操作+利用者 → Drafted → 付与ルール+種別(番号の振り直し1回))、`ReleaseMigrator`・`ReleaseReadModelChanges`(`empty_before` 9表・`id_only`・`declared` は作り直しの前後で行数が一致)、6検出器を `RebuildBlockers` に一本化、7つの個別コマンドは `AdminExecutable` を外し(CLI には残す)他の保留が陽性なら `events:migrate-release` を案内して拒否(バックアップ作成より前に拒否)、各 Migrator を段ごとの口に分割、種別の検証に `workflow_requests` を追加(高3)。
- テスト: `ReleaseCompositeScenarioTest`(10件。6つの旧形式の状態+祝日同期+特別休暇の申請の起票を同時に含む複合状態から、試し実行で何も変わらない・本実行が最後まで通る・2回目は対象なし・`read-models:rebuild --dry-run` が変更0・新設の表が埋まる・異常系で全て戻る・許可外の表のずれで失敗・削除の補正ログで中止・旧7コマンドの拒否)、`ReleaseMigrationTest`・`ReleaseReadModelChangesTest` ほか。複合テストは、旧7コマンドが拒否のたびにバックアップ表を残していた不具合を見つけた(修正済み)。
- 検証: backend 全件 2678件成功(終了コードが1になる環境事象は既知)。
- 調査で確認したこと: 複合テストで見つかった「`role_assignments` 等が再生で再現されない」は、`tests/TestCase.php` の `actingAs()` 互換処理がイベントを経ずに行を書くテスト側の問題で、本番の原則1・2の違反ではない(`app/` で `role_assignments`・`permission_role` を書くのは `AccessControlProjector` だけ)。作り直し系のテストで HTTP を使うときは `Sanctum::actingAs($admin, ['*'])` を使う(再発防止のヘルパーは未追加)。
- 未対応・ユーザー確認: MySQL での予行演習・本番複製のリハーサル(環境が無い)/ XSERVER の MySQL で `max_binlog_cache_size` の変更と長時間 CLI が可能か(不可なら2段に分ける予備案。コード未実装)/ メンテナンスの窓・補正待ちの許容時間 / 配備の区間だけ `php artisan down` を使う承認(方式A/B)/ `correction-pending:recheck` を管理画面に出すか(削除済み(20261205-resubmission-via-new-request-screen)。代替は docs/27 の tinker での `forget()`)/ 走査の例外時に止めない方針でよいか。
