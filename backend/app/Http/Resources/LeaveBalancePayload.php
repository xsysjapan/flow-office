<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * MyLeaveBalanceComposer の結果を `/leave/balance/mine` の応答の形(data の中身)にする。
 * GET /leave/balance/mine と GET /me/overview の leave ブロックが同じ形を返すために共有する。
 */
final class LeaveBalancePayload
{
    /**
     * @param  array<string, mixed>  $balance  MyLeaveBalanceComposer::compose() の戻り値
     * @return array<string, mixed>
     */
    public static function fromComposed(array $balance, Request $request): array
    {
        return [
            'paid' => [
                'total_remaining_days' => $balance['paid']['total_remaining_days'],
                'grants' => PaidLeaveGrantResource::collection($balance['paid']['grants'])->resolve($request),
            ],
            'special' => array_map(fn (array $row) => [
                'type_id' => $row['type_id'],
                'type_name' => $row['type_name'],
                'unit' => $row['unit'],
                'total_remaining_days' => $row['total_remaining_days'],
                'grants' => SpecialLeaveGrantResource::collection($row['grants'])->resolve($request),
            ], $balance['special']),
            'compensatory' => [
                'total_remaining_days' => $balance['compensatory']['total_remaining_days'],
                'total_remaining_minutes' => $balance['compensatory']['total_remaining_minutes'],
                'provisional_remaining_days' => $balance['compensatory']['provisional_remaining_days'],
                'provisional_remaining_minutes' => $balance['compensatory']['provisional_remaining_minutes'],
                'unallocated_days' => $balance['compensatory']['unallocated_days'],
                'unallocated_minutes' => $balance['compensatory']['unallocated_minutes'],
                'grants' => CompensatoryLeaveGrantResource::collection($balance['compensatory']['grants'])->resolve($request),
            ],
        ];
    }
}
