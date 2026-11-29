<?php

namespace Tests\Unit\SpecialLeave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\SpecialLeave\Commands\RequestSpecialLeave;
use App\Domain\SpecialLeave\Reactors\SpecialLeaveRequestOnWorkflowRequestReactor;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use Mockery;
use Tests\TestCase;

/**
 * 特別休暇申請の起票のReactor(ワークフローの formData から種別IDを読む)。種別IDは文字列(UUID)で、
 * 空なら既定値に逃がさず拒否する(旧い `(int) ?? 0` は 0 の種別を作ってしまうため廃止した)。
 */
class SpecialLeaveRequestWorkflowReactorTest extends TestCase
{
    private function drafted(array $formData): WorkflowRequestDrafted
    {
        return new WorkflowRequestDrafted(
            requestTypeId: null,
            requestTypeCode: null,
            applicantUserId: 'applicant-1',
            title: '特別休暇',
            formData: $formData,
            approverUserId: 'approver-1',
            subjectType: WorkflowRequestNotificationContent::SPECIAL_LEAVE_REQUEST,
            subjectId: 'request-1',
        );
    }

    public function test_the_type_id_from_the_form_data_is_passed_on_as_a_string(): void
    {
        $uuid = '0190a7c4-1111-4222-8333-444455556666';
        $bus = Mockery::mock(CommandBus::class);
        $bus->shouldReceive('dispatch')->once()->with(Mockery::on(
            fn (RequestSpecialLeave $command) => $command->specialLeaveTypeId === $uuid && $command->requestId === 'request-1',
        ));
        $this->app->instance(CommandBus::class, $bus);

        $this->reactor()->onWorkflowRequestDrafted($this->drafted([
            'special_leave_type_id' => $uuid, 'leave_type' => 'full', 'target_date' => '2026-10-01', 'reason' => '理由',
        ]));

        $this->addToAssertionCount(1);
    }

    public function test_a_missing_type_id_is_rejected_instead_of_becoming_zero(): void
    {
        $bus = Mockery::mock(CommandBus::class);
        $bus->shouldNotReceive('dispatch');
        $this->app->instance(CommandBus::class, $bus);

        $this->expectException(DomainRuleException::class);

        $this->reactor()->onWorkflowRequestDrafted($this->drafted([
            'leave_type' => 'full', 'target_date' => '2026-10-01',
        ]));
    }

    public function test_an_empty_type_id_is_rejected(): void
    {
        $bus = Mockery::mock(CommandBus::class);
        $bus->shouldNotReceive('dispatch');
        $this->app->instance(CommandBus::class, $bus);

        $this->expectException(DomainRuleException::class);

        $this->reactor()->onWorkflowRequestDrafted($this->drafted([
            'special_leave_type_id' => '', 'leave_type' => 'full', 'target_date' => '2026-10-01',
        ]));
    }

    private function reactor(): SpecialLeaveRequestOnWorkflowRequestReactor
    {
        return app(SpecialLeaveRequestOnWorkflowRequestReactor::class);
    }
}
