<?php

namespace App\Mcp\Tools\Clock;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\BackendSession;
use App\Mcp\Support\OffsetDateTime;
use App\Mcp\Support\ToolFailure;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Attendance\RecordTimedPunch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/**
 * 打刻4ツール(出勤・退勤・休憩開始・休憩終了)の共通部分。
 * punched_at を省略したときは従来どおり今の時刻で打刻する(/attendance/*。押した時刻)。
 * punched_at を指定したときは時刻指定の打刻として POST /attendance-punches で記録する(is_time_specified=true。
 * 変更セット 20261224-punch-time-specified 決定7)。時刻指定は attendance.entry の機能も必要なため、呼ぶ前に確かめる。
 * 宣言(requiredFeatures)は attendance.clock のまま。
 */
abstract class ClockPunchBase extends FlowOfficeTool
{
    /** 打刻の種別(punch_type。POST /attendance-punches の値)。 */
    abstract protected function punchType(): string;

    /** 時刻を省略したときの打刻(従来どおり、サーバー時刻で記録する)。 */
    abstract protected function recordNow(BackendApiClient $client): mixed;

    public function schema(JsonSchema $schema): array
    {
        return [
            'punched_at' => $schema->string()->nullable(),
            'work_date' => $schema->string()->nullable(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:clock'];
    }

    /**
     * backendの機能(Feature)。時刻を省略した打刻(/attendance/*)の要件。時刻指定は run() で attendance.entry を確かめる。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['attendance.clock'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。
     *
     * @return string[]
     */
    public function requiredPermissions(): array
    {
        return ['attendance.update'];
    }

    protected function rules(): array
    {
        return [
            'punched_at' => ['nullable', 'string', OffsetDateTime::rule()],
            'work_date' => ['nullable', 'string', 'date_format:Y-m-d'],
        ];
    }

    protected function messages(): array
    {
        return [
            'work_date.date_format' => '勤務日(work_date)は Y-m-d の形式で指定してください',
        ];
    }

    /** 空文字は未指定(null)として扱う。 */
    protected function normalizeInput(array $input): array
    {
        foreach (['punched_at', 'work_date'] as $key) {
            if (($input[$key] ?? null) === '') {
                $input[$key] = null;
            }
        }

        return $input;
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $punchedAt = $request->get('punched_at');
        $workDate = $request->get('work_date');

        if ($punchedAt === null) {
            if ($workDate !== null) {
                throw new ToolFailure('勤務日(work_date)は時刻(punched_at)と一緒に指定してください。');
            }

            return $this->recordNow($client);
        }

        // 持たない機能のAPIを呼ぶとbackendが403を返す。呼ぶ前に /access/me の features で判定し、案内を返す(記録はしない)。
        if (! app(BackendSession::class)->hasFeature('attendance.entry')) {
            return ['message' => 'この会社では時刻を指定した打刻を利用できません。時刻を省略して打刻してください(記録していません)。'];
        }

        return (new RecordTimedPunch($client))->handle($this->punchType(), (string) $punchedAt, $workDate === null ? null : (string) $workDate);
    }
}
