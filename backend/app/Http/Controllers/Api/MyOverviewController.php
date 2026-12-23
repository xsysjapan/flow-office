<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Queries\Overview\MyOverviewComposer;
use App\Support\TokenAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * 自分の情報の総合(今日の勤務・今月の残業・休暇残数・通知・タスク)を1回で返す。読み取り専用(副作用なし)。
 * ブロックの許可の判定と合成は MyOverviewComposer が行い、ここでは `include` の検証と応答の包みだけを行う。
 */
#[OA\Tag(name: '自分の情報', description: '自分の情報の総合(overview)')]
class MyOverviewController extends Controller
{
    #[OA\Get(
        path: '/me/overview',
        operationId: 'me.overview',
        summary: '自分の情報をブロックごとにまとめて取得する',
        description: '`include`(カンマ区切り。省略=許可のある全ブロック)で取り出すブロックを絞る。ブロックは profile・today・month・leave・notifications・tasks。許可の無いブロックはキーを省略し、`blocks_unavailable` にブロック名を入れる(理由は区別しない)。許可はトークンのscope(`profile:self:read`・`attendance:self:read`・`leave:self:read`・`notifications:self:read`・`tasks:self:read`)と本人のFeature・Permissionで決まる。`tasks.approvals_pending_count` は承認権限(`approval.execute`)を持つときだけ、`tasks.backoffice_tasks_count` はバックオフィスのFeatureと権限を持つときだけ出す。承認待ちは申請と勤怠の月次承認の合計で、同じ月を二重に数えない。日付の基準は利用者のタイムゾーン(無ければ既定)。副作用なし(通知を既読にしない)。',
        tags: ['自分の情報'],
        parameters: [new OA\Parameter(name: 'include', in: 'query', required: false, description: '取り出すブロック(カンマ区切り)。profile,today,month,leave,notifications,tasks のいずれか。未知の値は422', schema: new OA\Schema(type: 'string', example: 'today,month'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'include に未知の値')],
    )]
    public function __invoke(Request $request, MyOverviewComposer $composer): JsonResponse
    {
        $data = $request->validate(['include' => ['nullable', 'string']]);

        $include = null;
        if (($data['include'] ?? null) !== null) {
            $include = array_map('trim', explode(',', $data['include']));
            $unknown = array_values(array_diff($include, MyOverviewComposer::BLOCKS));
            if ($unknown !== []) {
                throw ValidationException::withMessages(['include' => ['指定できないブロックです: '.implode(', ', $unknown)]]);
            }
        }

        // 限定トークンのabilityの一覧。フルアクセス(通常のログイン・`*`)は null。
        $abilities = TokenAccess::hasFullAccess($request) ? null : array_values($request->user()->currentAccessToken()->abilities);

        return response()->json(['data' => $composer->compose($request->user(), $request, $abilities, $include)]);
    }
}
