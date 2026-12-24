<?php

namespace App\UseCases\Leave;

use App\Mcp\Support\BackendApiException;
use App\Mcp\Support\ToolFailure;
use App\UseCases\Ports\BackendPort;

/**
 * 休暇の申請(有給・特別休暇・代休・振替休日)。承認が必要かどうかはbackendが判定する(MCPは判定しない。原則9・11)。
 *
 * 経路(決定3): まず直接申請(POST /{kind}/requests)を呼ぶ。承認が必要な会社ではbackendが422(error_code=approval_required)で
 * 拒否するので、承認者が指定されていれば承認経路(POST /{kind}/requests/workflow)で申請し直す。承認者が無ければ、
 * 候補を探して再実行するよう案内を返す。承認不要の会社で承認者を指定しても直接申請が成功する。
 */
class RequestLeave
{
    public function __construct(private readonly BackendPort $backend) {}

    /**
     * @param  array<string, mixed>  $fields  backendの申請の項目(種別ごとの組み合わせは呼び出し前にツールが検証する)
     */
    public function handle(string $kind, array $fields, ?string $approverUserId): mixed
    {
        $path = LeaveKinds::PATHS[$kind];
        $body = $approverUserId === null ? $fields : [...$fields, 'approver_user_id' => $approverUserId];

        try {
            return $this->backend->post($path, $body);
        } catch (BackendApiException $e) {
            if (! self::isApprovalRequired($e)) {
                throw $e;
            }

            if ($approverUserId !== null) {
                return $this->backend->post($path.'/workflow', $body);
            }

            throw new ToolFailure(
                $e->getMessage().' 承認者を指定する必要があります。`list_approver_candidates` で承認者の候補を探し、approver_user_id を指定して再実行してください。',
            );
        }
    }

    /** backendが「承認が必要」で直接申請を拒否した応答か(文言ではなく error_code で判定する)。 */
    private static function isApprovalRequired(BackendApiException $e): bool
    {
        return $e->status === 422
            && is_array($e->body)
            && ($e->body['error_code'] ?? null) === LeaveKinds::APPROVAL_REQUIRED;
    }
}
