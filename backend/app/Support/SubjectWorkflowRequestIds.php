<?php

namespace App\Support;

use App\Models\AttendanceMonthWorkflowLink;
use App\Models\ExpenseClaimWorkflowLink;
use App\Models\ShiftSwapWorkflowLink;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * 経費精算・月次勤怠・振替休日申請に対応するワークフローID(workflow_request_id)の引き当て。
 * 各文脈の対応表(*_workflow_links。自文脈の読み取りビュー)だけを読み、workflow_requestsは読まない。
 *
 * - 経費・月次: 再申請で同じ対象に複数のワークフローが紐づく。stored_event_idが最大の行を最新とする
 *   (nullの行は最小として扱う)。
 * - 振替: 再申請ごとに新しい対象(1:1)なので対応表の1行。
 * - 対応表に行が無ければnull。
 *
 * 一覧はprefetchで対象ID一括(1回の問い合わせ)で引き、モデルごとの結果をWeakMapに保持する
 * (モデルの属性は書き換えない)。prefetchしていないモデルはその場で1回引く。
 */
final class SubjectWorkflowRequestIds
{
    public const KIND_EXPENSE_CLAIM = 'expense_claim';

    public const KIND_ATTENDANCE_MONTH = 'attendance_month';

    public const KIND_SHIFT_SWAP = 'shift_swap';

    /** @var WeakMap<Model, string>|null */
    private static ?WeakMap $resolved = null;

    /**
     * @param  iterable<int, Model>  $models
     */
    public static function prefetch(string $kind, iterable $models): void
    {
        $list = is_array($models) ? $models : iterator_to_array($models, false);
        if ($list === []) {
            return;
        }

        $map = self::map($kind, array_map(fn (Model $model) => (string) $model->getKey(), $list));
        $resolved = self::resolvedMap();

        foreach ($list as $model) {
            // 対応が無いモデルは''で保持する(WeakMapはnullをissetで判別できないため)。
            $resolved[$model] = $map[(string) $model->getKey()] ?? '';
        }
    }

    public static function for(string $kind, Model $model): ?string
    {
        $resolved = self::resolvedMap();

        if (! isset($resolved[$model])) {
            self::prefetch($kind, [$model]);
        }

        $value = $resolved[$model] ?? '';

        return $value === '' ? null : $value;
    }

    /**
     * @param  list<string>  $subjectIds
     * @return array<string, string> 対象ID => ワークフローID
     */
    public static function map(string $kind, array $subjectIds): array
    {
        if ($subjectIds === []) {
            return [];
        }

        [$query, $subjectColumn] = match ($kind) {
            self::KIND_EXPENSE_CLAIM => [ExpenseClaimWorkflowLink::query(), 'claim_id'],
            self::KIND_ATTENDANCE_MONTH => [AttendanceMonthWorkflowLink::query(), 'attendance_month_id'],
            self::KIND_SHIFT_SWAP => [ShiftSwapWorkflowLink::query(), 'shift_swap_request_id'],
        };

        $query->whereIn($subjectColumn, $subjectIds);

        if ($kind !== self::KIND_SHIFT_SWAP) {
            // 昇順に並べて後勝ちにする(stored_event_idが最大の行が残る。nullは最小)。
            $query->orderBy('stored_event_id');
        }
        $query->orderBy('workflow_request_id');

        $map = [];
        foreach ($query->get() as $link) {
            $map[(string) $link->getAttribute($subjectColumn)] = (string) $link->workflow_request_id;
        }

        return $map;
    }

    /**
     * @return WeakMap<Model, string>
     */
    private static function resolvedMap(): WeakMap
    {
        return self::$resolved ??= new WeakMap;
    }
}
