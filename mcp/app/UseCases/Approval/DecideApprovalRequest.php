<?php

namespace App\UseCases\Approval;

use App\Mcp\Support\BackendApiException;
use App\Mcp\Support\ToolFailure;
use App\UseCases\Ports\BackendPort;

/**
 * 承認・差戻し・却下(承認者本人の決裁)。できるかどうか(承認者本人・状態・自己承認・業務連携の申請の却下不可など)は
 * すべてbackendが判定する。承認は取り消せない(原則13)。backendの403は案内に変換し、422はbackendのメッセージをそのまま返す。
 */
class DecideApprovalRequest
{
    public function __construct(private readonly BackendPort $backend) {}

    /** 承認する。 */
    public function approve(string $requestId): mixed
    {
        return $this->decide('承認', $requestId, '/approve', []);
    }

    /** 差し戻す(コメント必須)。 */
    public function return(string $requestId, string $comment): mixed
    {
        return $this->decide('差し戻', $requestId, '/return', ['comment' => $comment]);
    }

    /** 却下する(理由必須)。業務と連携した申請(休暇・勤怠等)は backend が422にする(差戻しを使う)。 */
    public function reject(string $requestId, string $reason): mixed
    {
        return $this->decide('却下', $requestId, '/reject', ['reason' => $reason]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function decide(string $label, string $requestId, string $suffix, array $body): mixed
    {
        try {
            return $this->backend->post('/workflow-requests/'.$requestId.$suffix, $body);
        } catch (BackendApiException $e) {
            if ($e->status === 403) {
                throw new ToolFailure('この申請を'.$label.'する権限がありません。承認者本人だけが承認・差戻し・却下できます。(flow-office: '.$e->getMessage().')');
            }

            throw $e;
        }
    }
}
