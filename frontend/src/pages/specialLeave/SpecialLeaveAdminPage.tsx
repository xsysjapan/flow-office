import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Badge } from '../../components/Badge/Badge'
import { BulkActionDialog, type BulkActionResult } from '../../components/BulkActionDialog/BulkActionDialog'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { DatePicker } from '../../components/DatePicker/DatePicker'
import { EmptyState } from '../../components/EmptyState/EmptyState'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormField } from '../../components/FormField/FormField'
import { GrantTargetPicker, type GrantTargetMode } from '../../components/GrantTargetPicker/GrantTargetPicker'
import { LeaveUsageList } from '../../components/LeaveUsageList/LeaveUsageList'
import { PageHeader } from '../../components/PageHeader/PageHeader'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { ChangeGrantDaysButton } from '../../components/ChangeGrantDaysButton/ChangeGrantDaysButton'
import { RevokeGrantButton } from '../../components/RevokeGrantButton/RevokeGrantButton'
import { UserPicker } from '../../components/UserPicker/UserPicker'
import { Checkbox } from '../../components/ui/checkbox'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../../components/ui/dropdown-menu'
import { Input } from '../../components/ui/input'
import { NativeSelect } from '../../components/ui/native-select'
import { useQueryClient } from '@tanstack/react-query'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import {
  useAdminCancelSpecialLeaveRequest,
  useCreateSpecialLeaveGrantRule,
  useCreateSpecialLeaveType,
  useBulkGrantSpecialLeave,
  useChangeSpecialLeaveGrantedDays,
  useRevokeSpecialLeaveGrant,
  useSpecialLeaveGrantRules,
  useSpecialLeaveGrantRuleTargetUsers,
  useSpecialLeaveGrantsForUser,
  useSpecialLeaveTypes,
  useSpecialLeaveUsagesForUser,
  useUpdateSpecialLeaveType,
} from '../../hooks/useSpecialLeave'
import { useUpdateSpecialLeaveAutoGrantEnabled } from '../../hooks/useUsers'
import { isValidUuidParam } from '../../utils/searchParamValidators'

interface StepInput {
  continuous_service_months: number
  grant_days: number
}

/** 種別の行末「⋯」メニュー。付与要否・有効/無効の切替を即実行する(確認なし。成功はトースト)。 */
function SpecialLeaveTypeRowMenu({
  typeName,
  isPending,
  requiresGrant,
  isActive,
  onToggleRequiresGrant,
  onToggleActive,
}: {
  typeName: string
  isPending: boolean
  requiresGrant: boolean
  isActive: boolean
  onToggleRequiresGrant: () => void
  onToggleActive: () => void
}) {
  const [open, setOpen] = useState(false)
  const runAfterClose = (action: () => void) => (event: Event) => {
    event.preventDefault()
    setOpen(false)
    action()
  }

  return (
    <DropdownMenu open={open} onOpenChange={setOpen}>
      <DropdownMenuTrigger asChild>
        <Button size="sm" variant="secondary" isLoading={isPending} aria-label={`${typeName}の操作`}>
          ⋯
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <DropdownMenuItem onSelect={runAfterClose(onToggleRequiresGrant)}>
          {requiresGrant ? '付与不要にする' : '要付与に戻す'}
        </DropdownMenuItem>
        <DropdownMenuItem onSelect={runAfterClose(onToggleActive)}>{isActive ? '無効にする' : '有効にする'}</DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

function SpecialLeaveTypesCard() {
  const { data: types, isLoading, error } = useSpecialLeaveTypes()
  const createType = useCreateSpecialLeaveType()
  const updateType = useUpdateSpecialLeaveType()
  const { of: typeOf, rest: typeRest } = fieldErrors(createType.error, ['name', 'requires_grant'] as const)

  const [name, setName] = useState('')
  const [requiresGrant, setRequiresGrant] = useState(true)

  const handleCreate = () => {
    createType.mutate(
      { name, requires_grant: requiresGrant },
      {
        onSuccess: () => {
          notify.success(`特別休暇の種類「${name}」を追加しました`)
          setName('')
        },
      },
    )
  }

  return (
    <Card title="特別休暇の種類">
      {error && <ErrorMessage error={error} fallback="特別休暇種別の取得に失敗しました。" />}
      {typeRest != null && <ErrorMessage error={typeRest} />}

      {isLoading ? (
        <LoadingState />
      ) : (types ?? []).length === 0 ? (
        <div className="mb-5">
          <EmptyState
            title="特別休暇の種類はまだありません。作成するまで特別休暇メニューは表示されません。"
            description="下のフォームから種類名を入力して追加してください。"
          />
        </div>
      ) : (
        <ul className="mb-5 divide-y divide-border">
          {(types ?? []).map((type) => (
            <li key={type.id} className="flex items-center justify-between gap-3 py-2">
              <div className="flex items-center gap-3">
                <strong className="text-sm font-semibold text-foreground">{type.name}</strong>
                <span className="text-sm text-muted-foreground">{type.is_active ? '有効' : '無効'}</span>
                <span className="text-sm text-muted-foreground">
                  {type.requires_grant ? '要付与' : '付与不要(残数チェックなし)'}
                </span>
              </div>
              <div className="flex items-center gap-2">
                <SpecialLeaveTypeRowMenu
                  typeName={type.name}
                  isPending={updateType.isPending && updateType.variables?.id === type.id}
                  requiresGrant={type.requires_grant}
                  isActive={type.is_active}
                  onToggleRequiresGrant={() =>
                    updateType.mutate(
                      {
                        id: type.id,
                        input: { name: type.name, is_active: type.is_active, requires_grant: !type.requires_grant },
                      },
                      {
                        onSuccess: () =>
                          notify.success(`${type.name}を${type.requires_grant ? '付与不要' : '要付与'}にしました`),
                      },
                    )
                  }
                  onToggleActive={() =>
                    updateType.mutate(
                      {
                        id: type.id,
                        input: { name: type.name, is_active: !type.is_active, requires_grant: type.requires_grant },
                      },
                      {
                        onSuccess: () => notify.success(`${type.name}を${type.is_active ? '無効' : '有効'}にしました`),
                      },
                    )
                  }
                />
                {updateType.error && updateType.variables?.id === type.id && (
                  <ErrorMessage error={updateType.error} />
                )}
              </div>
            </li>
          ))}
        </ul>
      )}

      <div className="flex flex-wrap items-end gap-3">
        <FormField label="種類名(例: 誕生日休暇、代休)" htmlFor="special-leave-type-name" error={typeOf('name')}>
          <Input id="special-leave-type-name" value={name} onChange={(e) => setName(e.target.value)} />
        </FormField>
        <Button isLoading={createType.isPending} disabled={!name} onClick={handleCreate}>
          追加する
        </Button>
      </div>
      {!name && <p className="mt-1 text-xs text-muted-foreground">種類名を入力してください。</p>}
      <label className="mt-3 flex items-center gap-2 text-sm font-medium text-foreground">
        <Checkbox checked={requiresGrant} onCheckedChange={(checked) => setRequiresGrant(checked === true)} />
        事前の付与(残数)が必要
      </label>
      {typeOf('requires_grant') && <p className="mt-1 text-xs text-destructive">{typeOf('requires_grant')}</p>}
      <p className="mt-1 text-xs text-muted-foreground">
        チェックを外すと、忌引・代休のように事前の付与が無くても申請できる種類になります。
      </p>
    </Card>
  )
}

/** 付与ルールの対象条件にマッチする社員一覧(展開時のみ取得)。名前で絞り込み・ON/OFF即時反映。 */
function SpecialLeaveGrantRuleTargetUsersSection({ ruleId }: { ruleId: string }) {
  const { data: targetUsers, isLoading, error } = useSpecialLeaveGrantRuleTargetUsers(ruleId)
  const updateAutoGrantEnabled = useUpdateSpecialLeaveAutoGrantEnabled()
  const queryClient = useQueryClient()
  const [nameFilter, setNameFilter] = useState('')

  const filteredUsers = (targetUsers ?? []).filter((user) => user.name.includes(nameFilter))

  const handleToggle = (user: { id: string; name: string }, enabled: boolean) => {
    updateAutoGrantEnabled.mutate(
      { id: user.id, enabled },
      {
        onSuccess: () => {
          notify.success(`${user.name}の自動付与を${enabled ? '有効' : '無効'}にしました`)
          void queryClient.invalidateQueries({ queryKey: ['special-leave', 'grant-rules', ruleId, 'target-users'] })
        },
      },
    )
  }

  return (
    <div className="mt-3 rounded-md border border-border p-3">
      {error && <ErrorMessage error={error} fallback="対象社員の取得に失敗しました。" />}

      <FormField label="社員名で絞り込み" htmlFor={`special-leave-rule-${ruleId}-target-user-filter`}>
        <Input
          id={`special-leave-rule-${ruleId}-target-user-filter`}
          value={nameFilter}
          onChange={(e) => setNameFilter(e.target.value)}
        />
      </FormField>

      {isLoading ? (
        <LoadingState />
      ) : filteredUsers.length === 0 ? (
        <EmptyState title="対象社員はいません。" />
      ) : (
        <table className="mt-3 w-full text-sm">
          <thead>
            <tr className="border-b border-border text-left text-xs font-medium text-muted-foreground">
              <th className="py-1 pr-3">氏名</th>
              <th className="py-1 pr-3">働き方</th>
              <th className="py-1 pr-3">自動付与</th>
            </tr>
          </thead>
          <tbody>
            {filteredUsers.map((user) => (
              <tr key={user.id} className="border-b border-border last:border-0">
                <td className="py-1.5 pr-3 text-foreground">{user.name}</td>
                <td className="py-1.5 pr-3 text-muted-foreground">{user.work_style ?? '-'}</td>
                <td className="py-1.5 pr-3">
                  <label className="flex items-center gap-2">
                    <Checkbox
                      checked={user.special_leave_auto_grant_enabled}
                      onCheckedChange={(checked) => handleToggle(user, checked === true)}
                      aria-label={`${user.name}の特別休暇自動付与`}
                    />
                    {!user.special_leave_auto_grant_enabled && <Badge tone="warning">自動付与:無効</Badge>}
                  </label>
                  {updateAutoGrantEnabled.error && updateAutoGrantEnabled.variables?.id === user.id && (
                    <div className="mt-1">
                      <ErrorMessage error={updateAutoGrantEnabled.error} />
                    </div>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}

function SpecialLeaveGrantRulesCard() {
  const { data: types } = useSpecialLeaveTypes()
  const { data: rules, isLoading, error } = useSpecialLeaveGrantRules()
  const createRule = useCreateSpecialLeaveGrantRule()
  const { of, ofRow, rest } = fieldErrors(createRule.error, [
    'special_leave_type_id',
    'name',
    'min_attendance_rate',
    'first_grant_after_months',
    'grant_cycle_months',
    'expires_after_months',
    'is_active',
    'steps.*.continuous_service_months',
    'steps.*.grant_days',
  ] as const)
  const [expandedRuleIds, setExpandedRuleIds] = useState<Set<string>>(new Set())

  const toggleExpanded = (ruleId: string) => {
    setExpandedRuleIds((prev) => {
      const next = new Set(prev)
      if (next.has(ruleId)) {
        next.delete(ruleId)
      } else {
        next.add(ruleId)
      }
      return next
    })
  }

  const [specialLeaveTypeId, setSpecialLeaveTypeId] = useState<string | undefined>(undefined)
  const [ruleName, setRuleName] = useState('')
  const [minAttendanceRate, setMinAttendanceRate] = useState('')
  const [firstGrantAfterMonths, setFirstGrantAfterMonths] = useState('')
  const [grantCycleMonths, setGrantCycleMonths] = useState('')
  const [expiresAfterMonths, setExpiresAfterMonths] = useState('')
  const [isActive, setIsActive] = useState(true)
  const [steps, setSteps] = useState<StepInput[]>([])
  const [stepMonths, setStepMonths] = useState('')
  const [stepDays, setStepDays] = useState('')

  const handleAddStep = () => {
    if (!stepMonths || !stepDays) return
    setSteps((prev) => [...prev, { continuous_service_months: Number(stepMonths), grant_days: Number(stepDays) }])
    setStepMonths('')
    setStepDays('')
  }

  const handleCreateRule = () => {
    if (!specialLeaveTypeId) return
    createRule.mutate(
      {
        special_leave_type_id: specialLeaveTypeId,
        name: ruleName,
        min_attendance_rate: minAttendanceRate ? Number(minAttendanceRate) : undefined,
        first_grant_after_months: firstGrantAfterMonths ? Number(firstGrantAfterMonths) : undefined,
        grant_cycle_months: grantCycleMonths ? Number(grantCycleMonths) : undefined,
        expires_after_months: expiresAfterMonths ? Number(expiresAfterMonths) : undefined,
        is_active: isActive,
        steps: steps.length > 0 ? steps : undefined,
      },
      {
        onSuccess: () => {
          notify.success(`${ruleName}を作成しました`)
          setRuleName('')
          setMinAttendanceRate('')
          setFirstGrantAfterMonths('')
          setGrantCycleMonths('')
          setExpiresAfterMonths('')
          setIsActive(true)
          setSteps([])
        },
      },
    )
  }

  return (
    <Card title="自動付与ルール">
      {error && <ErrorMessage error={error} fallback="付与ルールの取得に失敗しました。" />}
      {rest != null && <ErrorMessage error={rest} />}

      {isLoading ? (
        <LoadingState />
      ) : (rules ?? []).length === 0 ? (
        <div className="mb-5">
          <EmptyState title="自動付与ルールはまだありません。" description="ルールを作成すると、対象社員へ自動的に特別休暇が付与されます。" />
        </div>
      ) : (
        <ul className="mb-5 divide-y divide-border">
          {(rules ?? []).map((rule) => (
            <li key={rule.id} className="py-3">
              <div className="flex items-center gap-3">
                <strong className="text-sm font-semibold text-foreground">
                  {rule.special_leave_type_name}: {rule.name}
                </strong>
                <span className="text-sm text-muted-foreground">{rule.is_active ? '有効' : '無効'}</span>
              </div>
              <dl className="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-sm">
                <dt className="font-medium text-muted-foreground">最低出勤率</dt>
                <dd className="text-foreground">{rule.min_attendance_rate}</dd>
                <dt className="font-medium text-muted-foreground">初回付与</dt>
                <dd className="text-foreground">{rule.first_grant_after_months}か月後</dd>
                <dt className="font-medium text-muted-foreground">付与サイクル</dt>
                <dd className="text-foreground">{rule.grant_cycle_months}か月ごと</dd>
                <dt className="font-medium text-muted-foreground">失効</dt>
                <dd className="text-foreground">
                  {rule.expires_after_months !== null ? `付与から${rule.expires_after_months}か月後` : '失効しない'}
                </dd>
              </dl>
              {rule.steps && rule.steps.length > 0 && (
                <ul className="mt-1 list-disc pl-4 text-sm text-muted-foreground">
                  {rule.steps.map((step, index) => (
                    <li key={index}>
                      継続勤務{step.continuous_service_months}か月→{step.grant_days}日
                    </li>
                  ))}
                </ul>
              )}
              <Button variant="secondary" size="sm" className="mt-2" onClick={() => toggleExpanded(rule.id)}>
                {expandedRuleIds.has(rule.id) ? '対象社員を閉じる' : '対象社員'}
              </Button>
              {expandedRuleIds.has(rule.id) && <SpecialLeaveGrantRuleTargetUsersSection ruleId={rule.id} />}
            </li>
          ))}
        </ul>
      )}

      <h3 className="mb-3 text-sm font-semibold text-foreground">新しい自動付与ルールを作成</h3>

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <FormField label="特別休暇の種類" htmlFor="special-leave-rule-type" required error={of('special_leave_type_id')}>
          <NativeSelect
            id="special-leave-rule-type"
            value={specialLeaveTypeId ?? ''}
            onChange={(e) => setSpecialLeaveTypeId(e.target.value || undefined)}
          >
            <option value="">選択してください</option>
            {(types ?? []).map((type) => (
              <option key={type.id} value={type.id}>
                {type.name}
              </option>
            ))}
          </NativeSelect>
        </FormField>

        <FormField label="ルール名" htmlFor="special-leave-rule-name" required error={of('name')}>
          <Input id="special-leave-rule-name" value={ruleName} onChange={(e) => setRuleName(e.target.value)} />
        </FormField>

        <FormField label="最低出勤率" htmlFor="special-leave-rule-min-attendance-rate" error={of('min_attendance_rate')}>
          <Input
            id="special-leave-rule-min-attendance-rate"
            type="number"
            value={minAttendanceRate}
            onChange={(e) => setMinAttendanceRate(e.target.value)}
          />
        </FormField>

        <FormField
          label="初回付与までの月数"
          htmlFor="special-leave-rule-first-grant-after-months"
          error={of('first_grant_after_months')}
        >
          <Input
            id="special-leave-rule-first-grant-after-months"
            type="number"
            value={firstGrantAfterMonths}
            onChange={(e) => setFirstGrantAfterMonths(e.target.value)}
          />
        </FormField>

        <FormField
          label="付与サイクル(月数)"
          htmlFor="special-leave-rule-grant-cycle-months"
          error={of('grant_cycle_months')}
        >
          <Input
            id="special-leave-rule-grant-cycle-months"
            type="number"
            value={grantCycleMonths}
            onChange={(e) => setGrantCycleMonths(e.target.value)}
          />
        </FormField>

        <FormField
          label="失効までの月数(空欄なら失効しない)"
          htmlFor="special-leave-rule-expires-after-months"
          error={of('expires_after_months')}
        >
          <Input
            id="special-leave-rule-expires-after-months"
            type="number"
            value={expiresAfterMonths}
            onChange={(e) => setExpiresAfterMonths(e.target.value)}
          />
        </FormField>
      </div>

      <label className="mt-4 mb-4 flex items-center gap-2 text-sm font-medium text-foreground">
        <Checkbox checked={isActive} onCheckedChange={(checked) => setIsActive(checked === true)} />
        有効
      </label>
      {of('is_active') && <p className="-mt-2 mb-4 text-xs text-destructive">{of('is_active')}</p>}

      <div className="mb-4 flex flex-wrap items-end gap-3">
        <FormField label="継続勤務(か月)" htmlFor="special-leave-rule-step-months">
          <Input
            id="special-leave-rule-step-months"
            type="number"
            value={stepMonths}
            onChange={(e) => setStepMonths(e.target.value)}
          />
        </FormField>
        <FormField label="付与日数" htmlFor="special-leave-rule-step-days">
          <Input
            id="special-leave-rule-step-days"
            type="number"
            value={stepDays}
            onChange={(e) => setStepDays(e.target.value)}
          />
        </FormField>
        <Button variant="secondary" onClick={handleAddStep}>
          追加
        </Button>
      </div>

      {steps.length > 0 && (
        <ul className="mb-4 list-disc pl-4 text-sm text-muted-foreground">
          {steps.map((step, index) => (
            <li key={index}>
              継続勤務{step.continuous_service_months}か月→{step.grant_days}日
              {[ofRow('steps', index, 'continuous_service_months'), ofRow('steps', index, 'grant_days')]
                .filter(Boolean)
                .map((message) => (
                  <span key={message} className="ml-2 text-xs text-destructive">
                    {message}
                  </span>
                ))}
            </li>
          ))}
        </ul>
      )}

      <div className="flex flex-col items-start gap-1">
        <Button isLoading={createRule.isPending} disabled={!specialLeaveTypeId || !ruleName} onClick={handleCreateRule}>
          ルールを作成
        </Button>
        {!specialLeaveTypeId ? (
          <p className="text-xs text-muted-foreground">特別休暇の種類を選択してください。</p>
        ) : !ruleName ? (
          <p className="text-xs text-muted-foreground">ルール名を入力してください。</p>
        ) : null}
      </div>
    </Card>
  )
}

function ManualGrantCard() {
  const { data: types } = useSpecialLeaveTypes()
  const [targetIds, setTargetIds] = useState<string[]>([])
  const [targetMode, setTargetMode] = useState<GrantTargetMode>('individual')
  const [targetGroupId, setTargetGroupId] = useState<string | undefined>(undefined)
  const [targetLabels, setTargetLabels] = useState<Record<string, string>>({})
  const [specialLeaveTypeId, setSpecialLeaveTypeId] = useState<string | undefined>(undefined)
  const [grantedOn, setGrantedOn] = useState('')
  const [expiresOn, setExpiresOn] = useState('')
  const [grantedDays, setGrantedDays] = useState('')
  const [grantReason, setGrantReason] = useState('')
  const [dialogOpen, setDialogOpen] = useState(false)
  // 再送を二重付与にしない識別子。確認ダイアログを開くたびに作り、同じダイアログでの再実行(通信エラー後など)では同じ値を送る。
  const [requestId, setRequestId] = useState(() => crypto.randomUUID())

  const bulkGrant = useBulkGrantSpecialLeave()
  // 手動付与(バックエンドの検証が項目キーで返す422を、対応する項目の下に出す)。
  const grantErrors = fieldErrors(bulkGrant.error, ['user_ids', 'user_ids.*', 'group_id', 'special_leave_type_id', 'granted_on', 'expires_on', 'granted_days', 'grant_reason'] as const)
  const grantTargetError = grantErrors.ofAny('user_ids')[0] ?? grantErrors.of('group_id')
  const revokeGrant = useRevokeSpecialLeaveGrant()
  const changeGrantedDays = useChangeSpecialLeaveGrantedDays()

  const singleTargetUserId = targetMode === 'individual' && targetIds.length === 1 ? targetIds[0] : undefined
  const { data: userGrants, isLoading: isLoadingUserGrants } = useSpecialLeaveGrantsForUser(singleTargetUserId ?? '')

  const isGroupTarget = targetMode === 'group'
  const hasTarget = targetIds.length > 0 && (!isGroupTarget || targetGroupId !== undefined)
  const targetSummary = isGroupTarget ? 'グループの所属メンバー' : `${targetIds.length}名`

  const openGrantDialog = () => {
    setRequestId(crypto.randomUUID())
    setDialogOpen(true)
  }

  /** 全部か無しか: 一括のAPIを1回呼ぶ。1人でも付与できないと422で何も付与されず、ダイアログが失敗の一覧を出して選択を残す。 */
  async function executeGrant(): Promise<BulkActionResult> {
    if (!specialLeaveTypeId) return { succeededIds: [], failures: [] }
    const response = await bulkGrant.mutateAsync({
      request_id: requestId,
      ...(isGroupTarget && targetGroupId !== undefined ? { group_id: targetGroupId } : { user_ids: targetIds }),
      special_leave_type_id: specialLeaveTypeId,
      granted_on: grantedOn,
      expires_on: expiresOn || undefined,
      granted_days: Number(grantedDays),
      grant_reason: grantReason || undefined,
    })
    return { succeededIds: response.data.map((item) => item.user_id), failures: [] }
  }

  const clearForm = () => {
    setGrantedOn('')
    setExpiresOn('')
    setGrantedDays('')
    setGrantReason('')
  }

  return (
    <Card title="手動付与">
      <FormField label="付与対象" htmlFor="special-leave-grant-target-users" required error={grantTargetError}>
        <GrantTargetPicker
          idPrefix="special-leave-grant-target"
          onResolvedChange={(ids, mode, labels, groupId) => {
            setTargetMode(mode)
            setTargetIds(ids)
            setTargetLabels(labels)
            setTargetGroupId(groupId)
          }}
        />
      </FormField>

      <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
        <FormField label="特別休暇の種類" htmlFor="special-leave-grant-type" required error={grantErrors.of('special_leave_type_id')}>
          <NativeSelect
            id="special-leave-grant-type"
            value={specialLeaveTypeId ?? ''}
            onChange={(e) => setSpecialLeaveTypeId(e.target.value || undefined)}
          >
            <option value="">選択してください</option>
            {(types ?? []).map((type) => (
              <option key={type.id} value={type.id}>
                {type.name}
              </option>
            ))}
          </NativeSelect>
        </FormField>

        <FormField label="付与日" htmlFor="special-leave-grant-granted-on" required error={grantErrors.of('granted_on')}>
          <DatePicker id="special-leave-grant-granted-on" value={grantedOn || undefined} onChange={(date) => setGrantedOn(date ?? '')} />
        </FormField>

        <FormField label="失効日(空欄なら失効しない)" htmlFor="special-leave-grant-expires-on" error={grantErrors.of('expires_on')}>
          <DatePicker id="special-leave-grant-expires-on" value={expiresOn || undefined} onChange={(date) => setExpiresOn(date ?? '')} />
        </FormField>

        <FormField label="付与日数" htmlFor="special-leave-grant-granted-days" required error={grantErrors.of('granted_days')}>
          <Input
            id="special-leave-grant-granted-days"
            type="number"
            value={grantedDays}
            onChange={(e) => setGrantedDays(e.target.value)}
          />
        </FormField>

        <FormField label="付与理由" htmlFor="special-leave-grant-reason" error={grantErrors.of('grant_reason')}>
          <Input id="special-leave-grant-reason" value={grantReason} onChange={(e) => setGrantReason(e.target.value)} />
        </FormField>
      </div>

      <div className="mt-4 flex flex-col items-start gap-1">
        <Button disabled={!hasTarget || !specialLeaveTypeId || !grantedOn || !grantedDays} onClick={openGrantDialog}>
          {isGroupTarget ? 'グループの所属メンバーに付与する' : `${targetIds.length}名に付与する`}
        </Button>
        {!hasTarget ? (
          <p className="text-xs text-muted-foreground">付与対象を選択してください。</p>
        ) : !specialLeaveTypeId ? (
          <p className="text-xs text-muted-foreground">特別休暇の種類を選択してください。</p>
        ) : !grantedOn ? (
          <p className="text-xs text-muted-foreground">付与日を選択してください。</p>
        ) : !grantedDays ? (
          <p className="text-xs text-muted-foreground">付与日数を入力してください。</p>
        ) : null}
      </div>

      <BulkActionDialog
        open={dialogOpen}
        onOpenChange={setDialogOpen}
        title={`${targetSummary}に特別休暇を付与しますか?`}
        summary={`${targetSummary}に、付与日${grantedOn}・${expiresOn ? `失効日${expiresOn}` : '失効なし'}で${grantedDays}日の特別休暇を付与します。`}
        description={
          isGroupTarget
            ? '付与は、実行した時点のグループの直接の所属メンバー(退職者を除く)に行います。1人でも付与できないと、誰にも付与しません。'
            : '1人でも付与できないと、誰にも付与しません。'
        }
        confirmLabel="付与する"
        resultTitle="付与の結果"
        resultMode="allOrNothing"
        itemLabels={targetLabels}
        onExecute={executeGrant}
        onSucceeded={clearForm}
        successMessage={(count) => `${count}名に特別休暇を付与しました`}
      />

      {singleTargetUserId !== undefined && (
        <div className="mt-6">
          <h3 className="mb-2 text-sm font-semibold text-foreground">対象社員の特別休暇付与状況</h3>
          {isLoadingUserGrants ? (
            <LoadingState />
          ) : (userGrants ?? []).length === 0 ? (
            <EmptyState title="特別休暇の付与はまだありません。" description="上のフォームから付与すると、ここに一覧が表示されます。" />
          ) : (
            <ul className="divide-y divide-border">
              {(userGrants ?? []).map((grant) => (
                <li key={grant.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm text-foreground">
                  <span>
                    {grant.special_leave_type_name}: {grant.granted_on} 〜 {grant.expires_on ?? 'なし'} / 残
                    {grant.remaining_days}日
                    {grant.status === 'revoked' && (
                      <Badge tone="neutral">取消済み{grant.revoke_reason ? `(${grant.revoke_reason})` : ''}</Badge>
                    )}
                  </span>
                  {grant.status === 'active' && (
                    <div className="flex items-center gap-2">
                    <ChangeGrantDaysButton
                      id={`change-days-${grant.id}`}
                      grantedOn={grant.granted_on}
                      currentDays={grant.granted_days}
                      usedDays={grant.used_days}
                      isPending={changeGrantedDays.isPending}
                      error={changeGrantedDays.error}
                      onChange={(days, reason) =>
                        changeGrantedDays.mutateAsync({ grantId: grant.id, grantedDays: days, reason })
                      }
                    />
                    <RevokeGrantButton
                      id={`revoke-reason-${grant.id}`}
                      grantedOn={grant.granted_on}
                      title="特別休暇付与を取り消しますか?"
                      description={`${grant.granted_on}付与分(${grant.granted_days}日)を取り消します。この操作は元に戻せません。`}
                      isPending={revokeGrant.isPending}
                      error={revokeGrant.error}
                      onRevoke={(reason) => revokeGrant.mutateAsync({ grantId: grant.id, reason })}
                      disabled={grant.used_days > 0}
                      disabledReason="既に消化された分は取り消せません。"
                    />
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </Card>
  )
}

function SpecialLeaveUsageCard() {
  const [searchParams, setSearchParams] = useSearchParams()
  const userIdParam = searchParams.get('userId')
  const userId = isValidUuidParam(userIdParam) ? (userIdParam ?? undefined) : undefined
  const { data, isLoading, error } = useSpecialLeaveUsagesForUser(userId ?? '')
  const adminCancel = useAdminCancelSpecialLeaveRequest(userId ?? '')

  useEffect(() => {
    if (userIdParam === null || isValidUuidParam(userIdParam)) return
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev)
        next.delete('userId')
        return next
      },
      { replace: true },
    )
  }, [userIdParam, setSearchParams])

  const handleUserChange = (value: string | undefined) => {
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev)
        if (value) {
          next.set('userId', value)
        } else {
          next.delete('userId')
        }
        return next
      },
      { replace: true },
    )
  }

  const isEmpty = userId !== undefined && !isLoading && !error && (data?.length ?? 0) === 0

  return (
    <Card title="使用状況">
      <div className="max-w-sm">
        <FormField label="対象社員" htmlFor="special-leave-usage-user">
          <UserPicker id="special-leave-usage-user" value={userId} onChange={handleUserChange} />
        </FormField>
      </div>

      {userId === undefined ? (
        <EmptyState title="対象社員を選択してください。" description="社員を選ぶと、その社員の特別休暇使用状況を確認できます。" />
      ) : isEmpty ? (
        <EmptyState
          title="特別休暇の使用状況はまだありません。"
          description="対象社員が特別休暇を消化すると、ここに消化記録が表示されます。"
          action={
            <Button variant="secondary" onClick={() => handleUserChange(undefined)}>
              社員選択をクリア
            </Button>
          }
        />
      ) : (
        <LeaveUsageList
          usages={data?.map((usage) => ({
            id: usage.id,
            usedOn: usage.used_on,
            usedDays: usage.used_days,
            usedMinutes: usage.used_minutes,
            usageType: usage.usage_type,
            requestStatus: usage.request_status,
            requestId: usage.special_leave_request_id,
          }))}
          isLoading={isLoading}
          error={error}
          errorFallback="特別休暇の使用状況の取得に失敗しました。"
          onCancelRequest={async (requestId) => {
            await adminCancel.mutateAsync(requestId)
            notify.success('特別休暇申請を取り消しました')
          }}
          isCancelling={adminCancel.isPending}
          cancelError={adminCancel.error}
        />
      )}
    </Card>
  )
}

/**
 * 特別休暇の種類・自動付与ルールの設定・手動付与・対象社員の履歴確認・付与取消を
 * 1画面にまとめて管理者・人事向けに提供する。
 */
export function SpecialLeaveAdminPage() {
  return (
    <div className="flex flex-col gap-6">
      <PageHeader description="特別休暇の種類・自動付与ルールを設定し、手動付与や使用状況も確認できます。" />
      <SpecialLeaveTypesCard />
      <SpecialLeaveGrantRulesCard />
      <ManualGrantCard />
      <SpecialLeaveUsageCard />
    </div>
  )
}
