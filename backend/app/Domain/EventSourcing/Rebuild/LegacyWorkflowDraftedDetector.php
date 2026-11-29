<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;

/**
 * 申請種別マスタを持つ申請(requestTypeId が null でない)の Drafted のうち、バックオフィスの設定(backofficeTaskSettings)が無い旧い行の件数
 * (docs/changesets/20261129-workflow-link-tables 論点3・4)。読み取りのみ。
 *
 * 件数が0でない間は、作り直すと旧いイベントからバックオフィスの設定の表が作れず、承認でタスクが作られなくなるため、
 * `ReadModelRebuilder::rebuild()` が拒否する(移行だけが拒否を外す)。補正待ちメンテナンス(`CorrectionPendingService`)の対象。
 */
final class LegacyWorkflowDraftedDetector
{
    public const COMMAND = 'events:backfill-workflow-drafted-backoffice-settings';

    /** stored_events.event_class(エイリアス)。 */
    public const EVENT_CLASS = 'workflow_request.drafted';

    public function count(): int
    {
        return count($this->legacyRows());
    }

    /**
     * 旧い行(id順)。
     *
     * @return list<object{id: int, aggregate_uuid: string, aggregate_version: ?int, event_properties: string}>
     */
    public function legacyRows(): array
    {
        $rows = DB::table('stored_events')
            ->where('event_class', self::EVENT_CLASS)
            ->orderBy('id')
            ->get(['id', 'aggregate_uuid', 'aggregate_version', 'event_properties'])
            ->all();

        return array_values(array_filter($rows, fn (object $row) => self::isLegacy((string) $row->event_properties)));
    }

    /** 申請種別マスタを持つのに、バックオフィスの設定が無い Drafted の本体(JSON)か。 */
    public static function isLegacy(string $json): bool
    {
        $payload = json_decode($json, true) ?? [];

        return ($payload['requestTypeId'] ?? null) !== null && ($payload['backofficeTaskSettings'] ?? null) === null;
    }

    public static function message(int $count): string
    {
        return "申請時点のバックオフィスの設定が無い申請の起票イベント(申請種別マスタを持つ)が{$count}件あります。作り直すと、承認でバックオフィスのタスクが作られなくなるため拒否します。"
            .'先に運用コマンド『申請時点のバックオフィス設定のイベント化』('.self::COMMAND.')を試し実行し、本実行してください。';
    }
}
