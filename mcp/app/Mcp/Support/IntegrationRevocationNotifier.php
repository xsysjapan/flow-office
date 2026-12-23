<?php

namespace App\Mcp\Support;

use App\Models\PendingIntegrationRevocation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * mcpの連携の失効(token_revoked)と、再接続による旧連携の置き換え(replaced)をbackendへ通知する
 * (POST {backend}/integrations/mcp-link/revoke。changesets/20261223-integration-revocation-sync 決定4・5)。
 * 認証は exchange と同じ共有シークレット(X-Mcp-Link-Secret)。
 *
 * - 送信はレスポンス送出後(app()->terminating)。通知の成否・遅延は利用者の応答と失効の成立に影響しない。
 * - 2xx: 完了。422(入力が不正で再送しても直らない): 破棄してreportする。
 *   それ以外(401・404・429・5xx・タイムアウト・例外・共有シークレット未設定): pending_integration_revocations に残し、
 *   mcp:retry-revocation-notices が next_attempt_at の来た行を再送する。
 * - 初回を含めて MAX_ATTEMPTS 回で破棄してreportする。バックオフは5分から最大60分。
 * - 持ち主のメール(owner_email)は本文にだけ入れ、ログ・例外メッセージには出さない。
 */
class IntegrationRevocationNotifier
{
    public const REASON_TOKEN_REVOKED = 'token_revoked';

    public const REASON_REPLACED = 'replaced';

    public const MAX_ATTEMPTS = 12;

    private const OUTCOME_DELIVERED = 'delivered';

    private const OUTCOME_DISCARDED = 'discarded';

    private const OUTCOME_RETRY = 'retry';

    /**
     * 失効の通知を予約する(レスポンス送出後に送る)。例外は外へ出さない。
     */
    public function notify(string $integrationId, string $reason, string $ownerEmail, ?string $replacedBy = null): void
    {
        if ($integrationId === '' || $ownerEmail === '') {
            return;
        }

        // 呼び出し元は replaced_by を必ず渡す。欠けていても例外のtrace(引数にメールを含む)を残さないよう警告だけ出す。
        if ($reason === self::REASON_REPLACED && ($replacedBy === null || $replacedBy === '')) {
            Log::warning('MCP integration revocation notice (replaced) has no replaced_by; not sent.');

            return;
        }

        $notice = ['integration_id' => $integrationId, 'reason' => $reason, 'owner_email' => $ownerEmail];
        if ($reason === self::REASON_REPLACED) {
            $notice['replaced_by'] = $replacedBy;
        }

        // terminating のコールバックは terminate のたびに呼ばれうるため、1回だけ送る。
        $done = false;
        app()->terminating(function () use ($notice, &$done): void {
            if ($done) {
                return;
            }
            $done = true;

            try {
                $result = $this->send($notice);
                if ($result['outcome'] === self::OUTCOME_RETRY) {
                    $this->enqueue($notice, $result['status']);
                }
            } catch (Throwable $e) {
                report(new RuntimeException('MCP integration revocation notice could not be handled: '.get_class($e)));
            }
        });
    }

    /**
     * 再送待ちの1行を再送する(mcp:retry-revocation-notices)。送れた行・破棄する行は削除する。
     */
    public function retry(PendingIntegrationRevocation $pending): void
    {
        $result = $this->send($pending->toNotice());

        if ($result['outcome'] !== self::OUTCOME_RETRY) {
            $pending->delete();

            return;
        }

        $attempts = $pending->attempts + 1;
        if ($attempts >= self::MAX_ATTEMPTS) {
            $pending->delete();
            report(new RuntimeException('MCP integration revocation notice was discarded after '.$attempts.' attempts.'));

            return;
        }

        $pending->forceFill([
            'attempts' => $attempts,
            'next_attempt_at' => now()->addSeconds(self::backoffSeconds($attempts)),
            'last_status' => $result['status'],
        ])->save();
    }

    /** 失敗回数に応じた次の再送までの秒数(5分・10分・20分・40分・以降60分)。 */
    public static function backoffSeconds(int $failedAttempts): int
    {
        return (int) min(300 * 2 ** max(0, $failedAttempts - 1), 3600);
    }

    /**
     * 1回送る。結果は配送・破棄(再送しない)・再送のいずれか。
     *
     * @param  array<string, string>  $notice
     * @return array{outcome: string, status: int|null}
     */
    private function send(array $notice): array
    {
        $secret = (string) config('mcp.link_shared_secret');
        if ($secret === '') {
            return ['outcome' => self::OUTCOME_RETRY, 'status' => null];
        }

        $url = rtrim((string) config('mcp.backend_api_base_url'), '/').'/integrations/mcp-link/revoke';

        try {
            $response = Http::withHeaders(['X-Mcp-Link-Secret' => $secret])
                ->acceptJson()
                ->connectTimeout((int) config('mcp.revocation_notice_connect_timeout_seconds', 3))
                ->timeout((int) config('mcp.revocation_notice_timeout_seconds', 5))
                ->post($url, $notice);
        } catch (Throwable $e) {
            // タイムアウト・接続失敗。例外メッセージは種別だけを記録する(URL・本文は出さない)。
            return ['outcome' => self::OUTCOME_RETRY, 'status' => null];
        }

        if ($response->successful()) {
            return ['outcome' => self::OUTCOME_DELIVERED, 'status' => $response->status()];
        }

        if ($response->status() === 422) {
            report(new RuntimeException('MCP integration revocation notice was rejected by backend (HTTP 422).'));

            return ['outcome' => self::OUTCOME_DISCARDED, 'status' => 422];
        }

        return ['outcome' => self::OUTCOME_RETRY, 'status' => $response->status()];
    }

    /** @param  array<string, string>  $notice */
    private function enqueue(array $notice, ?int $status): void
    {
        PendingIntegrationRevocation::query()->create([
            'integration_id' => $notice['integration_id'],
            'owner_email' => $notice['owner_email'],
            'reason' => $notice['reason'],
            'replaced_by' => $notice['replaced_by'] ?? null,
            'attempts' => 1,
            'next_attempt_at' => now()->addSeconds(self::backoffSeconds(1)),
            'last_status' => $status,
        ]);
    }
}
