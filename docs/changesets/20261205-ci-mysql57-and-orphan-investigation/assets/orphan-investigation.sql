-- ============================================================================
-- 孤児行の調査(読み取り専用・SELECT のみ)  変更セット 20261205-ci-mysql57-and-orphan-investigation(B11)
--
-- 対象: 親(attendance_days)の無い attendance_breaks・attendance_daily_calculations(本番ダンプのリハーサルで
--       休憩 8 件・日次計算 19 件が見つかった)。
-- 実行: 本番、または本番の複製 DB で、ユーザーが実行する。書き込まない。MySQL 5.7 で動くように書いてある
--       (CTE・ウィンドウ関数は使わない)。
--
-- 読み方(分類):
--   1. 削除経路由来
--      親の attendance_day.deleted がある、かつ、子の created_at が最後の削除イベントの時刻以前。
--      → 親を削除したときに子が残っていた。削除の経路(AttendanceDayProjector の明示的な削除、または
--        外部キーの cascade)が子を消せなかったことを示す。この区分が1件でもあれば、削除経路の修正を
--        別の変更セットにする(B11 ③)。
--   2. 作成前の残骸
--      親の attendance_day.created がある、かつ、子の created_at が最初の作成イベントの時刻より前。
--      または、親の作成・削除イベントが stored_events に1つも無い。
--      → 親が作られる前(または親のイベントが無い時代)に書かれた子。削除経路の整備より前の処理の残骸と
--        考えられる(変更セット 20261204-release-migration-rehearsal-fixes の推定)。
--   3. 要確認
--      上の 1・2 のどれにも当てはまらない。例: 親の削除イベントが無いのに親の行が無い(イベントを経ずに
--      親が消えた)、親の削除の後に子が書かれた。件数が多ければ、その場で原因を個別に調べる。
--
-- 補足:
--   - stored_events.event_class は短い別名(config/event-sourcing.php)。日次勤怠の作成・削除は
--     'attendance_day.created' と 'attendance_day.deleted'。
--   - 時刻は stored_events.created_at(イベントを書いた時刻)と、子の created_at(子の行を作った時刻)。
--     どちらも本番のセッションのタイムゾーン(JST)の値として比べる。
--   - 子の行の created_at が NULL の場合は分類 3(要確認)になる。
-- ============================================================================

-- 1) 孤児行の一覧と、親の作成・削除イベントの照合(行ごとの分類)
SELECT
    x.child_table,
    x.child_id,
    x.attendance_day_id,
    x.child_created_at,
    x.created_events,
    x.first_created_at,
    x.deleted_events,
    x.last_deleted_at,
    CASE
        WHEN x.deleted_events > 0 AND x.child_created_at <= x.last_deleted_at
            THEN '1. 削除経路由来'
        WHEN (x.created_events > 0 AND x.child_created_at < x.first_created_at)
            OR (x.created_events = 0 AND x.deleted_events = 0)
            THEN '2. 作成前の残骸'
        ELSE '3. 要確認'
    END AS classification
FROM (
    SELECT
        o.child_table,
        o.child_id,
        o.attendance_day_id,
        o.child_created_at,
        (SELECT COUNT(*) FROM stored_events e
            WHERE e.aggregate_uuid = o.attendance_day_id AND e.event_class = 'attendance_day.created') AS created_events,
        (SELECT MIN(e.created_at) FROM stored_events e
            WHERE e.aggregate_uuid = o.attendance_day_id AND e.event_class = 'attendance_day.created') AS first_created_at,
        (SELECT COUNT(*) FROM stored_events e
            WHERE e.aggregate_uuid = o.attendance_day_id AND e.event_class = 'attendance_day.deleted') AS deleted_events,
        (SELECT MAX(e.created_at) FROM stored_events e
            WHERE e.aggregate_uuid = o.attendance_day_id AND e.event_class = 'attendance_day.deleted') AS last_deleted_at
    FROM (
        SELECT 'attendance_breaks' AS child_table, b.id AS child_id, b.attendance_day_id, b.created_at AS child_created_at
        FROM attendance_breaks b
        LEFT JOIN attendance_days d ON d.id = b.attendance_day_id
        WHERE d.id IS NULL
        UNION ALL
        SELECT 'attendance_daily_calculations', c.id, c.attendance_day_id, c.created_at
        FROM attendance_daily_calculations c
        LEFT JOIN attendance_days d ON d.id = c.attendance_day_id
        WHERE d.id IS NULL
    ) o
) x
ORDER BY x.child_table, classification, x.child_created_at;

-- 2) 区分ごとの件数(表別)。結果を報告に書き写す(期待: 休憩 8 件・日次計算 19 件 の合計 27 件)
SELECT
    y.child_table,
    CASE
        WHEN y.deleted_events > 0 AND y.child_created_at <= y.last_deleted_at
            THEN '1. 削除経路由来'
        WHEN (y.created_events > 0 AND y.child_created_at < y.first_created_at)
            OR (y.created_events = 0 AND y.deleted_events = 0)
            THEN '2. 作成前の残骸'
        ELSE '3. 要確認'
    END AS classification,
    COUNT(*) AS orphan_rows
FROM (
    SELECT
        x.child_table,
        x.child_created_at,
        x.created_events,
        x.first_created_at,
        x.deleted_events,
        x.last_deleted_at
    FROM (
        SELECT
            o.child_table,
            o.child_created_at,
            (SELECT COUNT(*) FROM stored_events e
                WHERE e.aggregate_uuid = o.attendance_day_id AND e.event_class = 'attendance_day.created') AS created_events,
            (SELECT MIN(e.created_at) FROM stored_events e
                WHERE e.aggregate_uuid = o.attendance_day_id AND e.event_class = 'attendance_day.created') AS first_created_at,
            (SELECT COUNT(*) FROM stored_events e
                WHERE e.aggregate_uuid = o.attendance_day_id AND e.event_class = 'attendance_day.deleted') AS deleted_events,
            (SELECT MAX(e.created_at) FROM stored_events e
                WHERE e.aggregate_uuid = o.attendance_day_id AND e.event_class = 'attendance_day.deleted') AS last_deleted_at
        FROM (
            SELECT 'attendance_breaks' AS child_table, b.attendance_day_id, b.created_at AS child_created_at
            FROM attendance_breaks b
            LEFT JOIN attendance_days d ON d.id = b.attendance_day_id
            WHERE d.id IS NULL
            UNION ALL
            SELECT 'attendance_daily_calculations', c.attendance_day_id, c.created_at
            FROM attendance_daily_calculations c
            LEFT JOIN attendance_days d ON d.id = c.attendance_day_id
            WHERE d.id IS NULL
        ) o
    ) x
) y
GROUP BY y.child_table, classification
ORDER BY y.child_table, classification;

-- 3) 孤児の親の ID が stored_events に1件でもあるか(親のイベントの有無の全体像)
SELECT
    COUNT(DISTINCT o.attendance_day_id) AS orphan_parent_ids,
    COUNT(DISTINCT e.aggregate_uuid) AS parent_ids_found_in_stored_events
FROM (
    SELECT b.attendance_day_id
    FROM attendance_breaks b
    LEFT JOIN attendance_days d ON d.id = b.attendance_day_id
    WHERE d.id IS NULL
    UNION
    SELECT c.attendance_day_id
    FROM attendance_daily_calculations c
    LEFT JOIN attendance_days d ON d.id = c.attendance_day_id
    WHERE d.id IS NULL
) o
LEFT JOIN stored_events e ON e.aggregate_uuid = o.attendance_day_id;
