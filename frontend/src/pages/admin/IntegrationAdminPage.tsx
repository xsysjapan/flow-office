import { useState } from 'react'
import { useSearchParamsKeepingBackState } from '../../navigation/backState'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { EmptyState } from '../../components/EmptyState/EmptyState'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormField } from '../../components/FormField/FormField'
import { ListFilterBar } from '../../components/ListFilterBar/ListFilterBar'
import { filterWidth } from '../../components/ListFilterBar/filterWidth'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { PageHeader } from '../../components/PageHeader/PageHeader'
import { Pagination } from '../../components/Pagination/Pagination'
import { TextFilterInput } from '../../components/TextFilterInput/TextFilterInput'
import { NativeSelect } from '../../components/ui/native-select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table'
import { useAdminIntegrations, useDeleteAdminIntegration } from '../../hooks/useIntegrations'
import type { AdminIntegration, IntegrationClientType, IntegrationScopeType } from '../../api/types'
import { notify } from '../../lib/notify'
import { isOneOf, isValidPageParam } from '../../utils/searchParamValidators'
import { SCOPE_LABELS } from '../integrations/integrationScopes'

const CLIENT_TYPE_OPTIONS: Array<{ value: IntegrationClientType; label: string }> = [
  { value: 'api_client', label: 'APIクライアント' },
  { value: 'mcp_client', label: 'MCP連携' },
  { value: 'ai_application', label: 'AIアプリケーション' },
  { value: 'external_application', label: '外部アプリケーション' },
]

const CLIENT_TYPE_LABELS: Record<IntegrationClientType, string> = Object.fromEntries(
  CLIENT_TYPE_OPTIONS.map((option) => [option.value, option.label]),
) as Record<IntegrationClientType, string>

const STATUS_OPTIONS: Array<{ value: 'active' | 'disabled'; label: string }> = [
  { value: 'active', label: '有効' },
  { value: 'disabled', label: '無効' },
]

const STATUS_TONE: Record<'active' | 'disabled', 'success' | 'neutral'> = {
  active: 'success',
  disabled: 'neutral',
}

const FILTER_PARAM_KEYS = ['q', 'client_type', 'status'] as const

const CLIENT_TYPE_VALUES = CLIENT_TYPE_OPTIONS.map((option) => option.value)
const STATUS_VALUES = STATUS_OPTIONS.map((option) => option.value)

/** 所有者が社員でない連携(組織の連携)は「(組織)」と表示する。 */
function ownerName(integration: AdminIntegration): string {
  return integration.owner?.name ?? '(組織)'
}

/** 操作結果の文言に使う所有者の呼び方。組織の連携は「(組織)の」。 */
function ownerPrefix(integration: AdminIntegration): string {
  return integration.owner ? `${integration.owner.name}さんの` : '(組織)の'
}

function formatConnectedDate(value: string | null): string {
  return value ? new Date(value).toLocaleDateString('ja-JP') : '-'
}

function formatLastUsed(value: string | null): string {
  return value ? new Date(value).toLocaleString('ja-JP') : '未使用'
}

/**
 * 許可された操作の一覧用の要約。先頭1件の表示名と「ほかN件」を出し、全件は`full`(title・読み上げ用)で持つ。
 * 0件は「-」、1件はその表示名だけ(既存の表記に合わせる)。
 */
function summarizeScopes(scopes: IntegrationScopeType[]): { summary: string; full: string; hasMore: boolean } {
  const names = scopes.map((scope) => SCOPE_LABELS[scope] ?? scope)
  if (names.length === 0) return { summary: '-', full: '-', hasMore: false }
  const full = names.join(' / ')
  if (names.length === 1) return { summary: names[0], full, hasMore: false }
  return { summary: `${names[0]} ほか${names.length - 1}件`, full, hasMore: true }
}

/**
 * 管理者向けの連携管理一覧。全社員のAPI・MCP連携(有効・無効)を所有者つきで見て、
 * 不要な連携を削除する(`integration.manage`。権限の判定は管理メニューと管理画面のルートガードで行う)。
 * 検索語・絞り込み・ページはURL(`?q=...&client_type=...&status=...&page=...`)へ反映する(ui-interaction-patterns §2.10・§2.20)。
 */
export function IntegrationAdminPage() {
  const [searchParams, setSearchParams] = useSearchParamsKeepingBackState()
  const query = searchParams.get('q') ?? ''
  const clientTypeParam = searchParams.get('client_type')
  const statusParam = searchParams.get('status')
  const pageRaw = searchParams.get('page')
  const clientType = clientTypeParam !== null && isOneOf(clientTypeParam, CLIENT_TYPE_VALUES) ? clientTypeParam : undefined
  const status = statusParam !== null && isOneOf(statusParam, STATUS_VALUES) ? statusParam : undefined
  const page = pageRaw !== null && isValidPageParam(pageRaw) ? Number(pageRaw) : 1

  const [deleteTarget, setDeleteTarget] = useState<AdminIntegration | null>(null)

  const { data, isLoading, error } = useAdminIntegrations({
    q: query || undefined,
    clientType,
    status,
    page,
  })

  const isFiltered = Boolean(query || clientType || status)

  function updateParam(key: (typeof FILTER_PARAM_KEYS)[number], value: string) {
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev)
        if (value) next.set(key, value)
        else next.delete(key)
        next.delete('page')
        return next
      },
      { replace: true },
    )
  }

  function changePage(nextPage: number) {
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev)
        if (nextPage > 1) next.set('page', String(nextPage))
        else next.delete('page')
        return next
      },
      { replace: true },
    )
  }

  function clearFilters() {
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev)
        for (const key of FILTER_PARAM_KEYS) next.delete(key)
        next.delete('page')
        return next
      },
      { replace: true },
    )
  }

  const list = data?.data ?? []

  return (
    <div className="space-y-6">
      <PageHeader description="全社員のAPI・MCP連携を確認し、不要な連携を削除できます。" />
      <Card>
        <ListFilterBar className="mb-4" isFiltered={isFiltered} onClear={clearFilters}>
          <TextFilterInput
            label="キーワード"
            placeholder="所有者の氏名・社員番号・連携名"
            maxLength={100}
            className={filterWidth.keyword}
            value={query || null}
            onChange={(next) => updateParam('q', next ?? '')}
          />
          <FormField label="状態" htmlFor="integration-admin-status-filter" className={filterWidth.select}>
            <NativeSelect
              id="integration-admin-status-filter"
              value={status ?? ''}
              onChange={(e) => updateParam('status', e.target.value)}
            >
              <option value="">すべて</option>
              {STATUS_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </NativeSelect>
          </FormField>
          <FormField label="種別" htmlFor="integration-admin-client-type-filter" className={filterWidth.select}>
            <NativeSelect
              id="integration-admin-client-type-filter"
              value={clientType ?? ''}
              onChange={(e) => updateParam('client_type', e.target.value)}
            >
              <option value="">すべて</option>
              {CLIENT_TYPE_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </NativeSelect>
          </FormField>
        </ListFilterBar>

        {error && !data ? (
          <ErrorMessage error={error} fallback="連携一覧の取得に失敗しました。" />
        ) : isLoading ? (
          <LoadingState />
        ) : list.length === 0 ? (
          <EmptyState
            title={isFiltered ? '条件に一致する連携はありません。' : '連携はありません。'}
            description={isFiltered ? '検索条件を変えると表示される場合があります。' : undefined}
            action={
              isFiltered ? (
                <Button variant="secondary" onClick={clearFilters}>
                  検索条件をクリア
                </Button>
              ) : undefined
            }
          />
        ) : (
          <>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead className="whitespace-normal">所有者</TableHead>
                  <TableHead className="whitespace-normal">名称</TableHead>
                  <TableHead className="whitespace-normal">種別</TableHead>
                  <TableHead className="whitespace-normal min-w-40">許可された操作</TableHead>
                  <TableHead>状態</TableHead>
                  <TableHead className="whitespace-normal">接続・最終利用</TableHead>
                  <TableHead>操作</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {list.map((integration) => {
                  const statusKey = integration.status === 'disabled' ? 'disabled' : 'active'
                  const scopes = summarizeScopes(integration.scopes ?? [])
                  return (
                    <TableRow key={integration.id}>
                      <TableCell className="w-32 whitespace-normal">
                        <div className="font-medium text-foreground">{ownerName(integration)}</div>
                        {integration.owner && (
                          <div className="text-xs text-muted-foreground">{integration.owner.employee_number ?? '-'}</div>
                        )}
                      </TableCell>
                      <TableCell className="w-32 whitespace-normal font-medium text-foreground">
                        {integration.client_name}
                      </TableCell>
                      <TableCell className="w-24 whitespace-normal text-muted-foreground">
                        {CLIENT_TYPE_LABELS[integration.client_type]}
                      </TableCell>
                      <TableCell
                        className="min-w-40 whitespace-normal text-muted-foreground"
                        title={scopes.hasMore ? scopes.full : undefined}
                      >
                        {scopes.hasMore ? (
                          <>
                            <span aria-hidden="true">{scopes.summary}</span>
                            <span className="sr-only">{scopes.full}</span>
                          </>
                        ) : (
                          scopes.summary
                        )}
                      </TableCell>
                      <TableCell>
                        <Badge tone={STATUS_TONE[statusKey]}>{statusKey === 'disabled' ? '無効' : '有効'}</Badge>
                      </TableCell>
                      <TableCell className="whitespace-normal text-muted-foreground">
                        <div>接続: {formatConnectedDate(integration.created_at)}</div>
                        <div>最終利用: {formatLastUsed(integration.last_used_at)}</div>
                      </TableCell>
                      <TableCell className="whitespace-nowrap">
                        <Button size="sm" variant="danger" onClick={() => setDeleteTarget(integration)}>
                          削除する
                        </Button>
                      </TableCell>
                    </TableRow>
                  )
                })}
              </TableBody>
            </Table>
            {data && (
              <Pagination
                currentPage={data.meta.current_page}
                lastPage={data.meta.last_page}
                total={data.meta.total}
                onPageChange={changePage}
              />
            )}
          </>
        )}

        <DeleteIntegrationDialog target={deleteTarget} onClose={() => setDeleteTarget(null)} />
      </Card>
    </div>
  )
}

function DeleteIntegrationDialog({ target, onClose }: { target: AdminIntegration | null; onClose: () => void }) {
  const deleteIntegration = useDeleteAdminIntegration()

  const close = () => {
    deleteIntegration.reset()
    onClose()
  }

  return (
    <ConfirmActionDialog
      open={target !== null}
      onOpenChange={(open) => {
        if (!open) close()
      }}
      title="連携を削除しますか?"
      description={
        target
          ? `${ownerPrefix(target)}「${target.client_name}」を削除します。削除すると利用者のAPI・AIアプリの接続が切れ、元に戻せません。利用者は新しく連携し直す必要があります。`
          : ''
      }
      confirmLabel="削除する"
      isPending={deleteIntegration.isPending}
      error={deleteIntegration.error}
      onConfirm={() => {
        if (!target) return
        const message = `${ownerPrefix(target)}「${target.client_name}」を削除しました`
        deleteIntegration.mutate(target.id, {
          onSuccess: () => {
            notify.success(message)
            close()
          },
        })
      }}
    />
  )
}
