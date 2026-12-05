<?php

namespace App\Domain\EventSourcing\Rebuild;

/**
 * 特別休暇の種別のIDを持つイベントの payload の位置(移行の対象)。
 *
 * - 種別IDを持つ8つのイベントと付与ルールの作成のイベントは、トップレベルの `specialLeaveTypeId`。
 * - 特別休暇の申請の起票(`workflow_request.drafted` で subjectType が special_leave_request)は、`formData.special_leave_type_id`。
 *
 * 2026-11-29時点の一覧。増えたらここを足す(`grep -rn 'specialLeaveTypeId' app/Domain/<文脈>/Events` で確認)。
 */
final class SpecialLeaveTypeReferences
{
    /** 種別IDを持つイベント(stored_events.event_class)。 */
    public const EVENT_CLASSES = [
        'special_leave.requested',
        'special_leave.request_approved',
        'special_leave.request_cancelled',
        'special_leave.request_returned',
        'special_leave.request_resubmitted',
        'special_leave_grant_rule.created',
        'special_leave_account.grant_registered',
        'special_leave_account.usage_designated',
    ];

    public const DRAFTED_EVENT_CLASS = 'workflow_request.drafted';

    public const DRAFTED_SUBJECT_TYPE = 'special_leave_request';

    /** この種類のイベントを読むか(種別IDを持つ位置があるか)。 */
    public static function concerns(string $eventClass): bool
    {
        return in_array($eventClass, self::EVENT_CLASSES, true) || $eventClass === self::DRAFTED_EVENT_CLASS;
    }

    /**
     * payload の中の種別IDの値(位置ごと。無い場合は空)。
     *
     * @param  array<string, mixed>  $payload
     * @return list<mixed>
     */
    public static function values(string $eventClass, array $payload): array
    {
        if (in_array($eventClass, self::EVENT_CLASSES, true)) {
            return array_key_exists('specialLeaveTypeId', $payload) ? [$payload['specialLeaveTypeId']] : [];
        }

        if ($eventClass === self::DRAFTED_EVENT_CLASS && ($payload['subjectType'] ?? null) === self::DRAFTED_SUBJECT_TYPE
            && is_array($payload['formData'] ?? null) && array_key_exists('special_leave_type_id', $payload['formData'])) {
            return [$payload['formData']['special_leave_type_id']];
        }

        return [];
    }

    /**
     * payload の種別IDを `$map` で読み替えた payload。値が変わらなければ null。
     *
     * @param  array<string, mixed>  $payload
     * @param  callable(mixed): mixed  $map
     * @return array<string, mixed>|null
     */
    public static function rewrite(string $eventClass, array $payload, callable $map): ?array
    {
        if (in_array($eventClass, self::EVENT_CLASSES, true) && array_key_exists('specialLeaveTypeId', $payload)) {
            $new = $map($payload['specialLeaveTypeId']);
            if ($new === $payload['specialLeaveTypeId']) {
                return null;
            }
            $payload['specialLeaveTypeId'] = $new;

            return $payload;
        }

        if ($eventClass === self::DRAFTED_EVENT_CLASS && ($payload['subjectType'] ?? null) === self::DRAFTED_SUBJECT_TYPE
            && is_array($payload['formData'] ?? null) && array_key_exists('special_leave_type_id', $payload['formData'])) {
            $new = $map($payload['formData']['special_leave_type_id']);
            if ($new === $payload['formData']['special_leave_type_id']) {
                return null;
            }
            $payload['formData']['special_leave_type_id'] = $new;

            return $payload;
        }

        return null;
    }
}
