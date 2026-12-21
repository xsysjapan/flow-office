<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CompensatoryLeaveGrantResource;
use App\Http\Resources\PaidLeaveGrantResource;
use App\Http\Resources\SpecialLeaveGrantResource;
use App\Queries\Leave\MyLeaveBalanceComposer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 本人の休暇残数(有給・特別休暇・代休)をまとめて返す。読み取り専用(副作用なし)。
 * 合計や期限判定は休暇文脈のQueryと MyLeaveBalanceComposer が行い、ここでは応答の形に整えるだけ。
 */
#[OA\Tag(name: '休暇残数', description: '本人の休暇残数(有給・特別休暇・代休)の合計と付与一覧')]
class LeaveBalanceController extends Controller
{
    #[OA\Get(
        path: '/leave/balance/mine',
        operationId: 'leave.balance.mine',
        summary: '自分の休暇残数(有給・特別休暇・代休)を種別ごとにまとめて取得する',
        description: '`data.paid` は有給の残日数合計と付与一覧(`GET /paid-leave/grants/mine` と同じ付与)。`data.special` は本人に適用される有効な特別休暇種別ごとの残日数合計と付与一覧(付与が無い種別も0・空配列で返す。無効な種別は含めない。`unit` は残数の単位で、現状は常に `day`)。`data.compensatory` は代休の残日数合計・残分数合計と付与一覧(`GET /compensatory-leave/grants/mine` と同じ付与)。`total_remaining_*` は仮付与を含む合計。`provisional_remaining_days`・`provisional_remaining_minutes` はその合計のうち仮付与(付与の `is_provisional` が true。月次勤怠を提出するまで消化できない分)だけの内訳。`unallocated_days`・`unallocated_minutes` は代休の未充当の消化の合計(取消以外。申請中は全量、承認済みで充当できなかった分)で、`total_remaining_*` はこの分を差し引いた値。付与の `is_provisional` は status=draft の付与が true。残数に算入するのは期限内(expires_on が今日以降、無期限を含む)の付与のみ。今日は利用者のタイムゾーン基準。合計はバックエンドで計算する。',
        tags: ['休暇残数'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden(leave:self:read が無い連携トークン、または有給のFeatureが無い利用者)')],
    )]
    public function mine(Request $request, MyLeaveBalanceComposer $composer): JsonResponse
    {
        $balance = $composer->compose($request->user());

        return response()->json(['data' => [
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
        ]]);
    }
}
