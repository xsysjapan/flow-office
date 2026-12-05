<?php

namespace Tests\Unit\Workflow;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Workflow\Aggregates\RequestTypeAggregate;
use App\Domain\Workflow\Events\RequestTypeCreated;
use App\Domain\Workflow\Events\RequestTypeUpdated;
use App\Domain\Workflow\Support\RequestTypeIds;
use Spatie\EventSourcing\AggregateRoots\FakeAggregateRoot;
use Tests\TestCase;

/**
 * 申請種別の集約のルール(作成の重複・code の変更不可・更新で省略した項目の維持・名前の検証)と、
 * IDの決め方(uuid5(code))の単体テスト。DBは使わない。
 */
class RequestTypeAggregateTest extends TestCase
{
    private function created(string $code = 'business_card', string $name = '名刺申請'): RequestTypeCreated
    {
        return new RequestTypeCreated(
            code: $code,
            name: $name,
            description: '説明',
            formSchema: [['key' => 'quantity', 'type' => 'number']],
            requiresAttachment: true,
            attachmentMaxSizeKb: 100,
            attachmentAllowedExtensions: ['pdf'],
            eligibleRoleCodes: ['admin'],
            requiresBackofficeTask: true,
            backofficeTaskType: 'business_card',
            backofficeDepartment: '総務部',
            allowedStatusTransitions: ['not_started' => ['in_review']],
            isActive: true,
        );
    }

    private function aggregate(string $code = 'business_card'): FakeAggregateRoot
    {
        return RequestTypeAggregate::fake(RequestTypeIds::uuid($code));
    }

    public function test_the_id_is_a_uuid5_of_the_code_and_never_changes(): void
    {
        $this->assertSame('b19375dc-cb02-53e0-b39f-2e1729274481', RequestTypeIds::uuid('business_card'));
        $this->assertSame('0a7bf766-dea8-5ee6-b51b-36879f0fc694', RequestTypeIds::uuid('general_request'));
        $this->assertSame(RequestTypeIds::uuid('business_card'), RequestTypeIds::uuid('business_card'));
        $this->assertNotSame(RequestTypeIds::uuid('business_card'), RequestTypeIds::uuid('supply_request'));
    }

    public function test_create_records_every_value(): void
    {
        $this->aggregate()->when(fn (RequestTypeAggregate $a) => $a->recordCreated(
            'business_card', '名刺申請', '説明', [['key' => 'quantity', 'type' => 'number']], true, 100, ['pdf'], ['admin'], true,
            'business_card', '総務部', ['not_started' => ['in_review']], true,
        ))->assertRecorded([$this->created()]);
    }

    public function test_creating_the_same_code_again_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);
        $this->expectExceptionMessage('同じコードの申請種別が既にあります。');

        $this->aggregate()->given([$this->created()])->when(fn (RequestTypeAggregate $a) => $a->recordCreated(
            'business_card', '別名', null, [], false, null, null, null, false, null, null, null, true,
        ));
    }

    public function test_create_requires_a_code_and_a_name(): void
    {
        foreach ([['', '名前'], ['code', '  ']] as [$code, $name]) {
            try {
                $this->aggregate($code === '' ? 'x' : $code)->when(fn (RequestTypeAggregate $a) => $a->recordCreated(
                    $code, $name, null, [], false, null, null, null, false, null, null, null, true,
                ));
                $this->fail('空のコード・名前は拒否される');
            } catch (DomainRuleException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_update_keeps_omitted_values_and_writes_every_value(): void
    {
        $expected = new RequestTypeUpdated(
            code: 'business_card',
            name: '名刺申請(改)',
            description: '説明',
            formSchema: [['key' => 'quantity', 'type' => 'number']],
            requiresAttachment: true,
            attachmentMaxSizeKb: 100,
            attachmentAllowedExtensions: ['pdf'],
            eligibleRoleCodes: ['admin'],
            requiresBackofficeTask: true,
            backofficeTaskType: 'business_card',
            backofficeDepartment: '総務部',
            allowedStatusTransitions: ['not_started' => ['in_review']],
            isActive: true,
        );

        $this->aggregate()->given([$this->created()])
            ->when(fn (RequestTypeAggregate $a) => $a->recordUpdated(null, ['name' => '名刺申請(改)']))
            ->assertRecorded([$expected]);
    }

    public function test_update_can_deactivate_and_clear_a_nullable_value(): void
    {
        $this->aggregate()->given([$this->created()])
            ->when(fn (RequestTypeAggregate $a) => $a->recordUpdated('business_card', ['isActive' => false, 'description' => null]))
            ->assertRecorded([new RequestTypeUpdated(
                code: 'business_card',
                name: '名刺申請',
                description: null,
                formSchema: [['key' => 'quantity', 'type' => 'number']],
                requiresAttachment: true,
                attachmentMaxSizeKb: 100,
                attachmentAllowedExtensions: ['pdf'],
                eligibleRoleCodes: ['admin'],
                requiresBackofficeTask: true,
                backofficeTaskType: 'business_card',
                backofficeDepartment: '総務部',
                allowedStatusTransitions: ['not_started' => ['in_review']],
                isActive: false,
            )]);
    }

    public function test_update_after_update_uses_the_latest_values(): void
    {
        $first = new RequestTypeUpdated(
            'business_card', '名刺申請', '説明', [], false, null, null, null, false, null, null, null, false,
        );

        $this->aggregate()->given([$this->created(), $first])
            ->when(fn (RequestTypeAggregate $a) => $a->recordUpdated(null, ['name' => '再更新']))
            ->assertRecorded([new RequestTypeUpdated(
                'business_card', '再更新', '説明', [], false, null, null, null, false, null, null, null, false,
            )]);
    }

    public function test_the_code_cannot_be_changed(): void
    {
        $this->expectException(DomainRuleException::class);
        $this->expectExceptionMessage('申請種別のコードは変更できません。');

        $this->aggregate()->given([$this->created()])
            ->when(fn (RequestTypeAggregate $a) => $a->recordUpdated('other_code', ['name' => '名前']));
    }

    public function test_updating_an_unknown_type_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);

        $this->aggregate()->when(fn (RequestTypeAggregate $a) => $a->recordUpdated(null, ['name' => '名前']));
    }

    public function test_update_rejects_an_empty_name_and_unknown_fields(): void
    {
        foreach ([['name' => ' '], ['exportAmountField' => 'amount']] as $changes) {
            try {
                $this->aggregate()->given([$this->created()])->when(fn (RequestTypeAggregate $a) => $a->recordUpdated(null, $changes));
                $this->fail('拒否される: '.json_encode($changes));
            } catch (DomainRuleException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
