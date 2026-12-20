<?php

namespace Tests\UseCases;

use App\UseCases\Approval\ListApproverCandidates;
use Tests\Support\FakeBackendPort;
use Tests\TestCase;

/**
 * 承認者候補の検索のユースケース(フェイクのbackendを差して直接呼ぶ)。
 */
class ListApproverCandidatesTest extends TestCase
{
    private function user(string $id, string $name, ?string $department, ?string $jobTitle = null, string $email = ''): array
    {
        return ['id' => $id, 'name' => $name, 'email' => $email ?: "{$id}@example.com", 'department' => $department, 'job_title' => $jobTitle];
    }

    private function backendReturning(array $data, ?int $total = null): FakeBackendPort
    {
        return (new FakeBackendPort)->respond('GET /users/search', [
            'data' => $data,
            'meta' => ['total' => $total ?? count($data), 'per_page' => 20],
        ]);
    }

    public function test_sends_the_fixed_approval_filter_to_the_backend_search(): void
    {
        $backend = $this->backendReturning([]);

        (new ListApproverCandidates($backend))->handle('田中');

        $this->assertSame([[
            'method' => 'GET', 'path' => '/users/search',
            'query' => ['q' => '田中', 'permission' => 'approval.execute', 'matches_any_scope' => 1, 'per_page' => 20],
            'body' => [],
        ]], $backend->calls);
    }

    public function test_keeps_users_whose_name_or_department_or_job_title_matches_case_insensitively(): void
    {
        $backend = $this->backendReturning([
            $this->user('0190-a', 'Tanaka Taro', '営業部', '課長'),
            $this->user('0190-b', '佐藤 花子', '経理部', '部長'),
            $this->user('0190-c', '鈴木 一郎', '営業企画部', null),
        ]);

        $byName = (new ListApproverCandidates($backend))->handle('tanaka');
        $this->assertSame(['0190-a'], array_column($byName['candidates'], 'id'));

        $byDepartment = (new ListApproverCandidates($backend))->handle('営業');
        $this->assertSame(['0190-a', '0190-c'], array_column($byDepartment['candidates'], 'id'));

        $byTitle = (new ListApproverCandidates($backend))->handle('部長');
        $this->assertSame(['0190-b'], array_column($byTitle['candidates'], 'id'));
    }

    public function test_excludes_users_matched_only_by_email(): void
    {
        $backend = $this->backendReturning([
            $this->user('0190-a', '佐藤 花子', '経理部', null, 'sales-taro@example.com'),
        ]);

        $result = (new ListApproverCandidates($backend))->handle('sales');

        $this->assertSame([], $result['candidates']);
        $this->assertSame(1, $result['total_matched']);
    }

    public function test_returns_only_id_name_department_and_job_title_without_email(): void
    {
        $backend = $this->backendReturning([
            $this->user('0190-a', 'Tanaka Taro', '営業部', '課長', 'taro@example.com'),
        ]);

        $result = (new ListApproverCandidates($backend))->handle('Tanaka');

        $this->assertSame([['id' => '0190-a', 'name' => 'Tanaka Taro', 'department' => '営業部', 'job_title' => '課長']], $result['candidates']);
        $this->assertStringNotContainsString('taro@example.com', json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertFalse($result['truncated']);
        $this->assertArrayNotHasKey('message', $result);
    }

    public function test_marks_the_result_as_truncated_when_the_backend_has_more_than_one_page(): void
    {
        $backend = $this->backendReturning([$this->user('0190-a', '田中 太郎', '営業部')], total: 25);

        $result = (new ListApproverCandidates($backend))->handle('田中');

        $this->assertSame(25, $result['total_matched']);
        $this->assertTrue($result['truncated']);
        $this->assertSame('候補が多すぎます。氏名や所属をより具体的に指定してください', $result['message']);
    }

    public function test_is_not_truncated_when_the_total_is_exactly_one_page(): void
    {
        $backend = $this->backendReturning([], total: 20);

        $result = (new ListApproverCandidates($backend))->handle('田中');

        $this->assertFalse($result['truncated']);
        $this->assertArrayNotHasKey('message', $result);
    }

    public function test_counts_the_returned_users_when_the_backend_omits_meta(): void
    {
        $backend = (new FakeBackendPort)->respond('GET /users/search', [
            'data' => [$this->user('0190-a', '田中 太郎', '営業部')],
        ]);

        $result = (new ListApproverCandidates($backend))->handle('田中');

        $this->assertSame(1, $result['total_matched']);
    }
}
