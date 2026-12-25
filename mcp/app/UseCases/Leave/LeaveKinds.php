<?php

namespace App\UseCases\Leave;

/**
 * 休暇の種別(paid・special・compensatory・shift_swap)ごとのbackendの経路・必要な機能・案内名。
 * 種別の対応を1か所にまとめ、ツールとユースケースで同じ値を使う。
 */
final class LeaveKinds
{
    /** kind => backendの申請の経路(直接申請・承認経路・取消は この経路に続けて付ける) */
    public const PATHS = [
        'paid' => '/paid-leave/requests',
        'special' => '/special-leave/requests',
        'compensatory' => '/compensatory-leave/requests',
        'shift_swap' => '/shift-swap/requests',
    ];

    /** kind => 呼ぶ前に /access/me の features で確かめる機能。休暇は paid_leave.requests、振替休日は workflow.requests。 */
    public const FEATURES = [
        'paid' => 'paid_leave.requests',
        'special' => 'paid_leave.requests',
        'compensatory' => 'paid_leave.requests',
        'shift_swap' => 'workflow.requests',
    ];

    /** kind => 案内で使う名称 */
    public const LABELS = [
        'paid' => '有給休暇の申請',
        'special' => '特別休暇の申請',
        'compensatory' => '代休の申請',
        'shift_swap' => '振替休日の申請',
    ];

    /** backendが承認必須の会社への直接申請を拒否したときの error_code(LeaveApprovalRequiredException::ERROR_CODE) */
    public const APPROVAL_REQUIRED = 'approval_required';

    private function __construct() {}
}
