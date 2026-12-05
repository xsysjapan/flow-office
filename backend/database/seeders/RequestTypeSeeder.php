<?php

namespace Database\Seeders;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Commands\CreateRequestType;
use App\Domain\Workflow\Support\RequestTypeIds;
use App\Models\RequestType;
use Illuminate\Database\Seeder;

/**
 * docs/10-usecases-workflow.md UC-W001 の申請種別例を初期データとして投入する。
 * request_types はProjectorが書く派生データのため、CreateRequestType(Command)で作る(IDは code から決まる)。
 * 再実行に耐えるよう、既にあれば(同じIDの行があれば)何もしない。
 */
class RequestTypeSeeder extends Seeder
{
    public function run(): void
    {
        // UC-B005: 未着手→確認中→発注済→発送済→完了。
        $businessCardTransitions = [
            'not_started' => ['in_review', 'cancelled'],
            'in_review' => ['needs_fix', 'ordered', 'cancelled'],
            'needs_fix' => ['in_review', 'cancelled'],
            'ordered' => ['shipped', 'cancelled'],
            'shipped' => ['completed'],
        ];

        // UC-B006: 未着手→確認中→(在庫引当=処理中 または 欠品=発注済)→発送済→完了。
        $supplyTransitions = [
            'not_started' => ['in_review', 'cancelled'],
            'in_review' => ['needs_fix', 'processing', 'ordered', 'cancelled'],
            'needs_fix' => ['in_review', 'cancelled'],
            'processing' => ['shipped', 'cancelled'],
            'ordered' => ['shipped', 'cancelled'],
            'shipped' => ['completed'],
        ];

        // 通勤費・業務交通費・その他経費は docs/30-usecases-expense.md の専用ドメイン
        // (expense_claims / expense_items) に統合したため、'expense_reimbursement'/
        // 'commuting_expense' の汎用申請種別は定義しない。

        $types = [
            [
                'code' => 'business_card',
                'name' => '名刺申請',
                'description' => '名刺の新規作成・再作成申請',
                'form_schema' => [
                    ['key' => 'quantity', 'label' => '枚数', 'type' => 'number', 'required' => true],
                ],
                'requires_backoffice_task' => true,
                'backoffice_task_type' => 'business_card',
                'backoffice_department' => '総務部',
                'allowed_status_transitions' => $businessCardTransitions,
            ],
            [
                'code' => 'supply_request',
                'name' => '備品申請',
                'description' => '業務用備品の購入・貸与申請',
                'form_schema' => [
                    ['key' => 'item_name', 'label' => '品名', 'type' => 'text', 'required' => true],
                    ['key' => 'quantity', 'label' => '数量', 'type' => 'number', 'required' => true],
                ],
                'requires_backoffice_task' => true,
                'backoffice_task_type' => 'supply_request',
                'backoffice_department' => '総務部',
                'allowed_status_transitions' => $supplyTransitions,
            ],
            [
                'code' => 'address_change',
                'name' => '住所変更',
                'description' => '住所変更の届出',
                'form_schema' => [
                    ['key' => 'new_address', 'label' => '新しい住所', 'type' => 'text', 'required' => true],
                    ['key' => 'effective_date', 'label' => '変更日', 'type' => 'date', 'required' => true],
                ],
                'requires_backoffice_task' => true,
                'backoffice_task_type' => 'general_affairs',
                'backoffice_department' => '総務部',
            ],
            [
                'code' => 'certificate_issuance',
                'name' => '証明書発行',
                'description' => '在籍証明書等の発行申請',
                'form_schema' => [
                    ['key' => 'certificate_type', 'label' => '証明書種別', 'type' => 'text', 'required' => true],
                    ['key' => 'purpose', 'label' => '提出先・用途', 'type' => 'text', 'required' => true],
                ],
                'requires_backoffice_task' => true,
                'backoffice_task_type' => 'general_affairs',
                'backoffice_department' => '総務部',
            ],
            [
                'code' => 'attendance_confirmation_revert',
                'name' => '勤怠確定取消依頼',
                'description' => '承認されると、締め前(承認済み)の月次勤怠が未提出に戻り、日次実績を修正できるようになる依頼',
                'form_schema' => [
                    ['key' => 'target_year_month', 'label' => '対象年月', 'type' => 'text', 'required' => true],
                    ['key' => 'reason', 'label' => '取消理由', 'type' => 'text', 'required' => true],
                ],
                // 承認の時点でReactor(AttendanceMonthRevertOnConfirmationRevertRequestApprovedReactor)が
                // 月次勤怠を未提出に戻すため、バックオフィスタスクは作らない。
                'requires_backoffice_task' => false,
                'backoffice_task_type' => null,
                'backoffice_department' => null,
            ],
            [
                'code' => 'asset_loan',
                'name' => '備品貸出申請',
                'description' => '貸出方式が承認制(approval)の備品を借りるための申請。'.
                    '承認されただけでは貸出中にはならず、承認済み申請に基づき'.
                    'バックオフィスがLendAssetを実行して初めて貸与される'.
                    '(docs/26-usecases-asset-management.md参照)。',
                'form_schema' => [
                    ['key' => 'asset_id', 'label' => '対象備品', 'type' => 'uuid', 'required' => true],
                    ['key' => 'purpose', 'label' => '利用目的', 'type' => 'text', 'required' => false],
                ],
                // 承認完了後の処理(貸与)はAssetドメインのReactorがworkflow_request.approvedを
                // 購読して申請ステータスをasset_loan_requests.status=approvedへ反映するのみで、
                // バックオフィスタスクの自動生成は不要(LendAsset自体がバックオフィスの操作)。
                'requires_backoffice_task' => false,
                'backoffice_task_type' => null,
            ],
            [
                'code' => 'general_request',
                'name' => '一般申請',
                'description' => 'その他一般的な申請',
                'form_schema' => [
                    ['key' => 'detail', 'label' => '内容', 'type' => 'text', 'required' => true],
                ],
                'requires_backoffice_task' => false,
                'backoffice_task_type' => null,
            ],
        ];

        $bus = app(CommandBus::class);
        foreach ($types as $type) {
            if (RequestType::query()->whereKey(RequestTypeIds::uuid($type['code']))->exists()) {
                continue;
            }

            $bus->dispatch(new CreateRequestType(
                code: $type['code'],
                name: $type['name'],
                formSchema: $type['form_schema'],
                description: $type['description'] ?? null,
                requiresAttachment: $type['requires_attachment'] ?? null,
                attachmentMaxSizeKb: $type['attachment_max_size_kb'] ?? null,
                attachmentAllowedExtensions: $type['attachment_allowed_extensions'] ?? null,
                eligibleRoleCodes: $type['eligible_role_codes'] ?? null,
                requiresBackofficeTask: $type['requires_backoffice_task'] ?? null,
                backofficeTaskType: $type['backoffice_task_type'] ?? null,
                backofficeDepartment: $type['backoffice_department'] ?? null,
                allowedStatusTransitions: $type['allowed_status_transitions'] ?? null,
                isActive: $type['is_active'] ?? null,
            ));
        }
    }
}
