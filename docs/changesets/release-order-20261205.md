# 2026-12-05 の変更セット群のリリース順序(実装計画)

設計レビュー(2026-12-05)で、`read-models:rebuild` の前提が複数の変更セットで食い違うと指摘された。本書は、変更セット群を通した1本の順序と、再生成(`read-models:rebuild`)の扱いを固定する。実装結果で変わった場合は本書を直す。

## 順序

1. **リリース前の調査(再生成の前)**: B11 の孤児行の調査 SQL(`20261205-ci-mysql57-and-orphan-investigation/assets/orphan-investigation.sql`)を、本番(またはその複製)で、**どの `read-models:rebuild` よりも前**に実行する(再生成すると孤児が消えて証拠を失う)。孤児 27 件(休憩 8・日次計算 19)は、`ReadModelOrphans`(D5 で削除)が無くなるため、最初の再生成で `changed_tables` に出る。想定の差分として docs/27 に記載する。
2. **リリース A(小さい変更・依存の少ない順)**: `20261205-approval-not-required-submit-fix` → `20261205-release-migration-removal`(D5・D4) → `20261205-leave-resubmission-reason-and-lookup`(E4・E5・C5)。いずれも新しい ReadModel の表・列を伴わず、`read-models:rebuild` は不要。
3. **リリース B(ReadModel の追加・変更を伴う変更を1回の再生成にまとめる)**: `20261205-request-type-events`(スキーマの migration と運用コマンド `events:migrate-request-types`)、`20261205-attendance-special-leave-type-view`(`attendance_special_leave_types`)、`20261205-approval-api-unification`(対応表の `stored_event_id`・索引)、`20261205-approval-requirement-in-handlers`。手順:
   1. バックアップ(`data-correction`)。
   2. migration を適用してデプロイ(frontend と backend を同時に)。この時点で `request_types` の行は作成イベントを持たず、`read-models:rebuild` を実行すると `request_types` が消えるため、**再生成を拒否する保護**(下記)が有効。
   3. 運用コマンド `events:migrate-request-types` を試し実行 → 結果をユーザーに示して明示的な許可を得る → 実行(`request_type.created` の追加と `workflow_request.drafted` の `requestTypeId` の書き換え。内部で作り直しを行う場合は、本実行のトランザクション内で完結させる)。
   4. `read-models:rebuild`(試し実行 → 実行)。これで `attendance_special_leave_types`・対応表の `stored_event_id` も同時に埋まる。
   5. 保護を削除する(別の小さな変更。削除のタイミングを `request-type-events` の実装結果に記録する)。
4. 依存: リリース B の中では、`approval-requirement-in-handlers` は `approval-not-required-submit-fix`(リリース A)の後。`approval-api-unification` は `leave-resubmission-reason-and-lookup`(リリース A)の後。

## 再生成の保護(request-type-events)

D5 は `RebuildBlockers`・検出器(`LegacyDataDetector`)・`CorrectionPendingService` を削除する。`request_types` を書く Projector が配備された状態で、作成イベントの無い `request_types` の行があるまま `read-models:rebuild` が実行されると、行が消える。これを防ぐため、`request-type-events` で、`read-models:rebuild`(`ReadModelRebuilder` の入口)に「`request_types` に行があるのに `request_type.created` が1件も無ければ拒否する」検査を、旧基盤の流用ではなく新規の小さな実装として足す。移行コマンドの本番実行の記録の後に削除する。

## `read-models:rebuild` で埋まるもの(リリース B)
- `attendance_special_leave_types`(B3)、`expense_claim_workflow_links`・`attendance_month_workflow_links` の `stored_event_id`(B2)、`request_types`・`workflow_requests.request_type_id`(B4)。再生成前の間、B3 の種別名は空欄、B2 の `workflow_request_id`(経費・月次)は null(統合承認画面から承認できる)。
