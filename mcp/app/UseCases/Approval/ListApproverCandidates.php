<?php

namespace App\UseCases\Approval;

use App\UseCases\Ports\BackendPort;

/**
 * 承認者の候補を氏名・部署・役職で検索する(読み取り)。承認要否・承認権限の判定はbackendの提出時の判定に任せる。
 * 候補の絞り込みはbackendの候補検索(GET /users/search)が行う(限定トークンでは氏名・部署・役職にだけ一致し、
 * メールアドレスには一致しない)。ここでは再フィルタせず、backendの件数をそのまま返す。
 * メールアドレスは、backendが返しても候補には含めない(防御)。
 */
class ListApproverCandidates
{
    public const PER_PAGE = 20;

    public function __construct(private readonly BackendPort $backend) {}

    /**
     * @return array{candidates: list<array{id: mixed, name: mixed, department: mixed, job_title: mixed}>, total_matched: int, truncated: bool, message?: string}
     */
    public function handle(string $query): array
    {
        $response = $this->backend->get('/users/search', [
            'q' => $query,
            'permission' => 'approval.execute',
            'matches_any_scope' => 1,
            'per_page' => self::PER_PAGE,
        ]);

        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $total = (int) ($response['meta']['total'] ?? count($data));

        $candidates = [];
        foreach ($data as $user) {
            $candidates[] = [
                'id' => $user['id'] ?? null,
                'name' => $user['name'] ?? null,
                'department' => $user['department'] ?? null,
                'job_title' => $user['job_title'] ?? null,
            ];
        }

        $truncated = $total > self::PER_PAGE;
        $result = ['candidates' => $candidates, 'total_matched' => $total, 'truncated' => $truncated];
        if ($truncated) {
            $result['message'] = '候補が多すぎます。氏名や所属をより具体的に指定してください';
        }

        return $result;
    }
}
