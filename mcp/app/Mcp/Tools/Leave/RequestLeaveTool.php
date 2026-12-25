<?php

namespace App\Mcp\Tools\Leave;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\BackendSession;
use App\Mcp\Support\ToolFailure;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Leave\LeaveKinds;
use App\UseCases\Leave\RequestLeave;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * 休暇の申請(kind: paid・special・compensatory・shift_swap)。薄いアダプタ: 種別ごとの項目の組み合わせを検証し、
 * 機能を確かめ、業務の流れは App\UseCases\Leave\RequestLeave(直接申請→承認経路の再申請)に任せる。
 * 日数・残数・可否の判定はbackend(原則11)。
 */
#[IsDestructive(false)]
class RequestLeaveTool extends FlowOfficeTool
{
    protected string $name = 'request_leave';

    protected string $description = '休暇を申請する(kind: paid有給/special特別/compensatory代休/shift_swap振替)。'.
        '申請前にget_my_leave_requestsで重複を確認(leave:self:readが要る)。承認者が要る会社はapprover_user_idを指定(無ければlist_approver_candidatesで探す)。'.
        '代休の応答のwarningsは利用者に伝える。申請内容は利用者に確認してから呼ぶ。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(array_keys(LeaveKinds::PATHS))->required(),
            'dates' => $schema->array()->items($schema->string())->nullable()->description('paid・special: 申請日(Y-m-d)の配列。複数日は全日(full)のみ'),
            'target_date' => $schema->string()->nullable()->description('compensatory・shift_swap: 対象日(Y-m-d)'),
            'leave_type' => $schema->string()->enum(['full', 'am_half', 'pm_half', 'hourly'])->nullable(),
            'hours' => $schema->number()->nullable()->description('hourlyのみ必須(0.5以上)'),
            'special_leave_type_id' => $schema->string()->nullable()->description('special: 特別休暇の種別ID'),
            'substitute_date' => $schema->string()->nullable()->description('shift_swap: 振替先の休日(Y-m-d)'),
            'approver_user_id' => $schema->string()->nullable()->format('uuid'),
            'reason' => $schema->string()->nullable(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['leave:self:create'];
    }

    protected function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(array_keys(LeaveKinds::PATHS))],
            'dates' => ['nullable', 'array', 'min:1'],
            'dates.*' => ['required', 'date_format:Y-m-d'],
            'target_date' => ['nullable', 'date_format:Y-m-d'],
            'leave_type' => ['nullable', Rule::in(['full', 'am_half', 'pm_half', 'hourly'])],
            'hours' => ['nullable', 'numeric', 'min:0.5'],
            'special_leave_type_id' => ['nullable', 'string'],
            'substitute_date' => ['nullable', 'date_format:Y-m-d'],
            'approver_user_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string'],
        ];
    }

    protected function messages(): array
    {
        return [
            'kind.in' => 'kind は paid・special・compensatory・shift_swap のいずれかを指定してください',
            'dates.*.date_format' => '日付は Y-m-d の形式で指定してください',
            'target_date.date_format' => '対象日は Y-m-d の形式で指定してください',
            'substitute_date.date_format' => '振替先の休日は Y-m-d の形式で指定してください',
            'approver_user_id.uuid' => '承認者IDが不正です。`list_approver_candidates`で調べた候補のIDを指定してください',
        ];
    }

    /** 空文字・空配列は未指定(null)として扱う。 */
    protected function normalizeInput(array $input): array
    {
        foreach (['target_date', 'leave_type', 'special_leave_type_id', 'substitute_date', 'approver_user_id', 'reason'] as $key) {
            if (($input[$key] ?? null) === '') {
                $input[$key] = null;
            }
        }
        if (($input['dates'] ?? null) === []) {
            $input['dates'] = null;
        }

        return $input;
    }

    /**
     * 種別ごとの項目(表は変更セット 20261224-mcp-leave-requests 決定2)。表に反する入力はbackendを呼ばずに拒否する。
     * 表の「○」(任意)を超えた検証(backendの業務判定)はしない。
     */
    private const ALLOWED = [
        'paid' => ['dates', 'leave_type', 'hours', 'approver_user_id', 'reason'],
        'special' => ['special_leave_type_id', 'dates', 'leave_type', 'hours', 'approver_user_id', 'reason'],
        'compensatory' => ['target_date', 'leave_type', 'hours', 'approver_user_id', 'reason'],
        'shift_swap' => ['target_date', 'substitute_date', 'approver_user_id', 'reason'],
    ];

    /** 必須(●)の項目。hours は hourly のときだけ必須(下で判定)。 */
    private const REQUIRED = [
        'paid' => ['dates', 'leave_type'],
        'special' => ['special_leave_type_id', 'dates', 'leave_type'],
        'compensatory' => ['target_date', 'leave_type'],
        'shift_swap' => ['target_date', 'substitute_date'],
    ];

    /** 種別で指定できない項目の候補(backendの項目名)。 */
    private const SHAPE_FIELDS = ['dates', 'target_date', 'leave_type', 'hours', 'special_leave_type_id', 'substitute_date'];

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $kind = (string) $request->get('kind');
        $fields = $this->fieldsFor($kind, $request);

        // 持たない機能のAPIを呼ぶとbackendが403を返す。呼ぶ前に /access/me の features で判定し、案内を返す(申請はしない)。
        if (! app(BackendSession::class)->hasFeature(LeaveKinds::FEATURES[$kind])) {
            return ['message' => 'この会社では'.LeaveKinds::LABELS[$kind].'を利用できません。'];
        }

        return (new RequestLeave($client))->handle($kind, $fields, $request->get('approver_user_id'));
    }

    /**
     * 種別の項目の組み合わせを検証し、backendへ送る項目(null を除く)を返す。承認者は別に渡す。
     *
     * @return array<string, mixed>
     */
    private function fieldsFor(string $kind, Request $request): array
    {
        $label = LeaveKinds::LABELS[$kind];
        $input = [];
        foreach (self::ALLOWED[$kind] as $field) {
            // 承認者は申請の項目ではなく経路の入力(RequestLeave が承認経路で使う)。
            if ($field === 'approver_user_id') {
                continue;
            }
            $value = $request->get($field);
            if ($value !== null) {
                $input[$field] = $value;
            }
        }

        foreach (self::SHAPE_FIELDS as $field) {
            if (! in_array($field, self::ALLOWED[$kind], true) && $request->get($field) !== null) {
                throw new ToolFailure("{$label}では {$field} は指定できません。");
            }
        }

        foreach (self::REQUIRED[$kind] as $field) {
            if (! isset($input[$field])) {
                throw new ToolFailure("{$label}には {$field} が必要です。");
            }
        }

        $leaveType = $input['leave_type'] ?? null;
        if (in_array('hours', self::ALLOWED[$kind], true)) {
            if ($leaveType === 'hourly' && ! isset($input['hours'])) {
                throw new ToolFailure('時間単位の休暇(leave_type=hourly)には hours(時間数。0.5以上)が必要です。');
            }
            if ($leaveType !== 'hourly' && isset($input['hours'])) {
                throw new ToolFailure('hours は時間単位の休暇(leave_type=hourly)のときだけ指定できます。');
            }
        }

        if (isset($input['dates']) && count($input['dates']) > 1 && $leaveType !== 'full') {
            throw new ToolFailure('期間・複数日の申請は全日(leave_type=full)だけ指定できます。');
        }

        return $input;
    }
}
