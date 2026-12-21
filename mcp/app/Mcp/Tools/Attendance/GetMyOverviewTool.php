<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * 自分の情報の総合(backend GET /me/overview)を呼ぶ。応答は加工せず backend の形のまま返す。
 *
 * 必要スコープは profile:self:read だけ。許可の無いブロックは backend が省いて blocks_unavailable に入れるため、
 * 縮小した連携でも403にならず連携が失効しない。ブロックごとに backend が判定する追加の許可は次のとおり(docs/25)。
 *   profile: profile:self:read
 *   today・month: attendance:self:read(+ 勤怠のFeature)
 *   leave: leave:self:read(+ paid_leave.requests のFeature)
 *   notifications: notifications:self:read
 *   tasks: tasks:self:read(承認待ち件数は承認権限、バックオフィス件数はバックオフィスの権限とFeatureが要る)
 */
#[IsReadOnly]
#[IsIdempotent]
class GetMyOverviewTool extends FlowOfficeTool
{
    protected string $name = 'get_my_overview';

    protected string $description = '今の自分の状況(今日の勤務・今月の残業・休暇残数・通知・タスク)をまとめて取得する。'.
        '応答の data には取得できたブロックだけが入る。profile(氏名・所属)・today(今日の勤務状態・予定・休憩・休暇区分)・'.
        'month(今月の対象年月・残業時間(分)・勤務日数・確定状況)・leave(休暇残数。get_my_leave_balance と同じ内容)・'.
        'notifications(直近の通知と未確認件数)・tasks(自分の申請の状態別件数・承認待ち件数・担当のバックオフィスタスク件数。'.
        '承認待ち件数は承認権限がある場合だけ出る)。'.
        'include(配列。profile・today・month・leave・notifications・tasks から選ぶ。省略時は取得できる全ブロック)で取り出すブロックを絞れる。'.
        '許可が無いブロックや、この会社で使えないブロックは省かれ、そのブロック名が blocks_unavailable に入る(エラーにはならない)。'.
        '休暇残数の詳細(付与ごと・期限)は get_my_leave_balance を使う。';

    /** backendの GET /me/overview の include に指定できるブロック名。 */
    private const BLOCKS = ['profile', 'today', 'month', 'leave', 'notifications', 'tasks'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'include' => $schema->array()
                ->items($schema->string()->enum(self::BLOCKS))
                ->description('取り出すブロック(配列。カンマ区切りの文字列でも可)。省略時は取得できる全ブロック'),
        ];
    }

    public function requiredScopes(): array
    {
        return ['profile:self:read'];
    }

    /**
     * カンマ区切りの文字列も受け付け、配列にそろえる(backendへはカンマ区切りの文字列で送る)。
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function normalizeInput(array $input): array
    {
        if (is_string($input['include'] ?? null)) {
            $input['include'] = array_values(array_filter(
                array_map('trim', explode(',', $input['include'])),
                fn (string $block) => $block !== '',
            ));
        }

        return $input;
    }

    protected function rules(): array
    {
        return [
            'include' => ['nullable', 'array'],
            'include.*' => ['string', 'in:'.implode(',', self::BLOCKS)],
        ];
    }

    protected function messages(): array
    {
        return [
            'include.*.in' => 'include は profile・today・month・leave・notifications・tasks のいずれかを指定してください',
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $include = (array) ($request->get('include') ?? []);

        return $client->get('/me/overview', $include === [] ? [] : ['include' => implode(',', $include)]);
    }
}
