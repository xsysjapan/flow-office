<?php

namespace Tests\Unit\Workflow;

use App\Domain\Workflow\Support\WorkflowRequestViewPolicy;
use App\Models\EntityShare;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * 申請詳細の閲覧判定(WorkflowRequestViewPolicy)。フルアクセス(Web)と限定トークン(連携)の境界、共有先の扱いを直接確かめる。
 */
class WorkflowRequestViewPolicyTest extends TestCase
{
    use RefreshDatabase;

    private WorkflowRequestViewPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new WorkflowRequestViewPolicy;
    }

    /** 保存しない申請(判定に使う列だけ)。 */
    private function request(?string $subjectType = null, ?string $subjectId = null, ?User $applicant = null, ?User $approver = null): WorkflowRequest
    {
        $request = new WorkflowRequest;
        $request->forceFill([
            'applicant_user_id' => ($applicant ?? User::factory()->create())->id,
            'approver_user_id' => ($approver ?? User::factory()->create())->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ]);

        return $request;
    }

    public function test_a_request_without_a_subject_is_visible_to_anyone_with_full_access(): void
    {
        $request = $this->request();

        $this->assertTrue($this->policy->canView($request, User::factory()->create(), true));
    }

    public function test_a_request_without_a_subject_is_visible_only_to_the_applicant_and_approver_for_a_limited_token(): void
    {
        $applicant = User::factory()->create();
        $approver = User::factory()->create();
        $request = $this->request(null, null, $applicant, $approver);

        $this->assertTrue($this->policy->canView($request, $applicant, false));
        $this->assertTrue($this->policy->canView($request, $approver, false));
        $this->assertFalse($this->policy->canView($request, User::factory()->create(), false));
    }

    public function test_a_request_with_a_subject_is_visible_to_a_stranger_only_when_shared(): void
    {
        $subjectId = (string) Str::uuid();
        $request = $this->request('expense_claim', $subjectId);
        $stranger = User::factory()->create();

        $this->assertFalse($this->policy->canView($request, $stranger, true));
        $this->assertFalse($this->policy->canView($request, $stranger, false));

        EntityShare::query()->create([
            'shareable_type' => 'expense_claim',
            'shareable_id' => $subjectId,
            'shared_with_user_id' => $stranger->id,
            'shared_by_user_id' => User::factory()->create()->id,
            'shared_at' => now(),
        ]);

        $this->assertTrue($this->policy->canView($request, $stranger, true));
        $this->assertTrue($this->policy->canView($request, $stranger, false));
    }

    public function test_authorize_view_throws_403_for_a_limited_token_stranger(): void
    {
        $request = $this->request();

        try {
            $this->policy->authorizeView($request, User::factory()->create(), false);
            $this->fail('403を期待した');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }
}
