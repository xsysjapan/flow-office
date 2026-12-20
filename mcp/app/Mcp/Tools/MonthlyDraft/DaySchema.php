<?php

namespace App\Mcp\Tools\MonthlyDraft;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;

/**
 * 日次勤怠編集系・月次勤怠系ツール共通の1日分入力スキーマ(mcp-server/src/tools/monthlyDraft.ts
 * の dayShape に対応)。
 */
final class DaySchema
{
    public static function schema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'date' => $schema->string()->pattern('^\d{4}-\d{2}-\d{2}$')->required(),
            'startTime' => $schema->string()->pattern('^\d{2}:\d{2}$'),
            'endTime' => $schema->string()->pattern('^\d{2}:\d{2}$'),
            'breaks' => $schema->array()->items($schema->object([
                'startTime' => $schema->string()->required(),
                'endTime' => $schema->string(),
            ])),
            'workLocationType' => $schema->string()->enum([
                'office', 'remote', 'client_site', 'business_trip', 'direct_to_site', 'direct_from_site', 'other',
            ]),
            'workDescription' => $schema->string(),
            'source' => $schema->string()->enum([
                'source_document', 'existing_clock_event', 'existing_attendance', 'work_schedule',
                'employment_rule', 'ai_inferred', 'user_confirmed', 'user_manual_input', 'admin_correction',
            ]),
            'confidence' => $schema->string()->enum(['high', 'medium', 'low']),
        ]);
    }
}
