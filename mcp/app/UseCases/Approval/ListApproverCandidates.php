<?php

namespace App\UseCases\Approval;

use App\UseCases\Ports\BackendPort;

/**
 * 承認者の候補を氏名・所属で検索する(読み取り)。承認要否・承認権限の判定はbackendの提出時の判定に任せる。
 * backendの候補検索(GET /users/search)は氏名・メールに部分一致するため、ここで氏名・所属に一致する
 * 候補だけに絞る(メールアドレスだけの一致は表示しない)。メールアドレスは返さない。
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
            if (! $this->matchesNameOrDepartment($user, $query)) {
                continue;
            }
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

    /** @param  array<string, mixed>  $user */
    private function matchesNameOrDepartment(array $user, string $query): bool
    {
        foreach (['name', 'department', 'job_title'] as $field) {
            $value = (string) ($user[$field] ?? '');
            if ($value !== '' && mb_stripos($value, $query) !== false) {
                return true;
            }
        }

        return false;
    }
}
