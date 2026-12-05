<?php

namespace App\Domain\Workflow\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Workflow\Events\RequestTypeCreated;
use App\Domain\Workflow\Events\RequestTypeUpdated;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 申請種別1件の集約(集約IDは RequestTypeIds::uuid($code))。
 * 状態として全項目の現在値を持ち、更新で省略された項目は現在値を使う。`code` は作成後に変更できない。
 */
class RequestTypeAggregate extends AggregateRoot
{
    /** 更新で変更できる項目(イベントの項目名)。`code` は含まない。 */
    public const UPDATABLE_FIELDS = [
        'name', 'description', 'formSchema', 'requiresAttachment', 'attachmentMaxSizeKb',
        'attachmentAllowedExtensions', 'eligibleRoleCodes', 'requiresBackofficeTask',
        'backofficeTaskType', 'backofficeDepartment', 'allowedStatusTransitions', 'isActive',
    ];

    private bool $exists = false;

    private string $code = '';

    /** @var array<string, mixed> */
    private array $values = [];

    /**
     * @param  array<int|string, mixed>  $formSchema
     * @param  list<string>|null  $attachmentAllowedExtensions
     * @param  list<string>|null  $eligibleRoleCodes
     * @param  array<string, list<string>>|null  $allowedStatusTransitions
     */
    public function recordCreated(
        string $code,
        string $name,
        ?string $description,
        array $formSchema,
        bool $requiresAttachment,
        ?int $attachmentMaxSizeKb,
        ?array $attachmentAllowedExtensions,
        ?array $eligibleRoleCodes,
        bool $requiresBackofficeTask,
        ?string $backofficeTaskType,
        ?string $backofficeDepartment,
        ?array $allowedStatusTransitions,
        bool $isActive,
    ): self {
        if ($this->exists) {
            throw new DomainRuleException('同じコードの申請種別が既にあります。');
        }
        $this->assertValid($code, $name);

        $this->recordThat(new RequestTypeCreated(
            code: $code,
            name: $name,
            description: $description,
            formSchema: $formSchema,
            requiresAttachment: $requiresAttachment,
            attachmentMaxSizeKb: $attachmentMaxSizeKb,
            attachmentAllowedExtensions: $attachmentAllowedExtensions,
            eligibleRoleCodes: $eligibleRoleCodes,
            requiresBackofficeTask: $requiresBackofficeTask,
            backofficeTaskType: $backofficeTaskType,
            backofficeDepartment: $backofficeDepartment,
            allowedStatusTransitions: $allowedStatusTransitions,
            isActive: $isActive,
        ));

        return $this;
    }

    /**
     * @param  array<string, mixed>  $changes  変更する項目だけ(UPDATABLE_FIELDS のキー)。含まれない項目は現在値を使う
     */
    public function recordUpdated(?string $code, array $changes): self
    {
        if (! $this->exists) {
            throw new DomainRuleException('申請種別が見つかりません。');
        }
        if ($code !== null && $code !== $this->code) {
            throw new DomainRuleException('申請種別のコードは変更できません。');
        }
        $unknown = array_diff(array_keys($changes), self::UPDATABLE_FIELDS);
        if ($unknown !== []) {
            throw new DomainRuleException('変更できない項目です: '.implode(', ', $unknown));
        }

        $v = array_merge($this->values, $changes);
        $this->assertValid($this->code, (string) $v['name']);

        $this->recordThat(new RequestTypeUpdated(
            code: $this->code,
            name: (string) $v['name'],
            description: $v['description'],
            formSchema: $v['formSchema'],
            requiresAttachment: (bool) $v['requiresAttachment'],
            attachmentMaxSizeKb: $v['attachmentMaxSizeKb'],
            attachmentAllowedExtensions: $v['attachmentAllowedExtensions'],
            eligibleRoleCodes: $v['eligibleRoleCodes'],
            requiresBackofficeTask: (bool) $v['requiresBackofficeTask'],
            backofficeTaskType: $v['backofficeTaskType'],
            backofficeDepartment: $v['backofficeDepartment'],
            allowedStatusTransitions: $v['allowedStatusTransitions'],
            isActive: (bool) $v['isActive'],
        ));

        return $this;
    }

    protected function applyRequestTypeCreated(RequestTypeCreated $event): void
    {
        $this->exists = true;
        $this->code = $event->code;
        $this->values = $this->valuesOf($event);
    }

    protected function applyRequestTypeUpdated(RequestTypeUpdated $event): void
    {
        $this->values = $this->valuesOf($event);
    }

    /** @return array<string, mixed> */
    private function valuesOf(RequestTypeCreated|RequestTypeUpdated $event): array
    {
        return [
            'name' => $event->name,
            'description' => $event->description,
            'formSchema' => $event->formSchema,
            'requiresAttachment' => $event->requiresAttachment,
            'attachmentMaxSizeKb' => $event->attachmentMaxSizeKb,
            'attachmentAllowedExtensions' => $event->attachmentAllowedExtensions,
            'eligibleRoleCodes' => $event->eligibleRoleCodes,
            'requiresBackofficeTask' => $event->requiresBackofficeTask,
            'backofficeTaskType' => $event->backofficeTaskType,
            'backofficeDepartment' => $event->backofficeDepartment,
            'allowedStatusTransitions' => $event->allowedStatusTransitions,
            'isActive' => $event->isActive,
        ];
    }

    private function assertValid(string $code, string $name): void
    {
        if (trim($code) === '') {
            throw new DomainRuleException('申請種別のコードを入力してください。');
        }
        if (trim($name) === '') {
            throw new DomainRuleException('申請種別の名前を入力してください。');
        }
    }
}
