<?php

namespace Tests\UseCases;

use App\Mcp\Support\BackendApiException;
use App\Mcp\Support\ToolFailure;
use App\UseCases\Approval\DecideApprovalRequest;
use Tests\Support\FakeBackendPort;
use Tests\TestCase;

class DecideApprovalRequestTest extends TestCase
{
    private const ID = '0190a1b2-0000-7000-8000-000000000301';

    public function test_approve_posts_to_the_approve_route_with_an_empty_body(): void
    {
        $backend = (new FakeBackendPort)->respond('POST /workflow-requests/'.self::ID.'/approve', ['status' => 'approved']);

        $this->assertSame(['status' => 'approved'], (new DecideApprovalRequest($backend))->approve(self::ID));
        $this->assertSame([['method' => 'POST', 'path' => '/workflow-requests/'.self::ID.'/approve', 'query' => [], 'body' => []]], $backend->calls);
    }

    public function test_return_and_reject_post_their_comment_or_reason(): void
    {
        $backend = (new FakeBackendPort)
            ->respond('POST /workflow-requests/'.self::ID.'/return', ['status' => 'returned'])
            ->respond('POST /workflow-requests/'.self::ID.'/reject', ['status' => 'rejected']);

        (new DecideApprovalRequest($backend))->return(self::ID, '確認してください');
        (new DecideApprovalRequest($backend))->reject(self::ID, '対象外');

        $this->assertSame(['comment' => '確認してください'], $backend->calls[0]['body']);
        $this->assertSame(['reason' => '対象外'], $backend->calls[1]['body']);
    }

    public function test_a_403_becomes_guidance_that_only_the_approver_can_decide(): void
    {
        $backend = (new FakeBackendPort)->respond('POST /workflow-requests/'.self::ID.'/approve', new BackendApiException('承認者ではありません', 403, null));

        try {
            (new DecideApprovalRequest($backend))->approve(self::ID);
            $this->fail('ToolFailure expected');
        } catch (ToolFailure $e) {
            $this->assertStringContainsString('承認者本人だけが承認・差戻し・却下できます', $e->getMessage());
            $this->assertStringContainsString('承認者ではありません', $e->getMessage());
        }
    }

    public function test_a_422_is_rethrown_with_the_backend_message(): void
    {
        $backend = (new FakeBackendPort)->respond('POST /workflow-requests/'.self::ID.'/reject', new BackendApiException('業務と連携した申請は却下できません。', 422, null));

        $this->expectException(BackendApiException::class);
        (new DecideApprovalRequest($backend))->reject(self::ID, 'x');
    }
}
