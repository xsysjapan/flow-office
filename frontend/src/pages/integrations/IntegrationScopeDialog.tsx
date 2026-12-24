import { Fragment, useState } from 'react'
import { ApiError } from '../../api/client'
import type { ApplicationIntegration, IntegrationScopeType } from '../../api/types'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { Checkbox } from '../../components/ui/checkbox'
import { useChangeIntegrationScopes, useGrantableScopes } from '../../hooks/useIntegrations'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import {
  REQUIRED_SCOPE,
  SCOPE_LABELS,
  isScopeSelectable,
  isSameScopeSet,
  scopeNote,
  visibleSelectableScopes,
} from './integrationScopes'

/** 422の`scopes`(配列の項目を含む)以外のエラーだけが残るか。残りが無い422は送信全体のエラーとして出さない。 */
function isOnlyScopeValidation(error: unknown): boolean {
  if (!(error instanceof ApiError) || error.status !== 422) return false
  return Object.keys(error.errors ?? {}).every((key) => key === 'scopes' || key.startsWith('scopes.'))
}

/**
 * 連携の「許可する操作を変更」ダイアログ。許可画面(McpLinkPage)と同じチェックボックス群で、
 * 必須の`profile:self:read`は固定。選択肢は付与できるスコープ(`useGrantableScopes`)だけで、ただし既に付与済みのものは
 * 一覧に無くても残して外せるようにする。付与できる一覧の取得中・失敗時は選択肢を出さず、保存もできない。
 * 更新系は`allows_write_scopes`がfalseのとき新たには選べない(許可済みのものは外せる)。
 * 差分が無いと保存できない。保存は即時反映で、成功すると一覧を取り直して閉じる。
 * 開くたびに連携の現在の許可内容から始めるため、呼び出し側は連携ごとに`key`を付けて描画する。
 */
export function IntegrationScopeDialog({
  integration,
  onClose,
}: {
  integration: ApplicationIntegration
  onClose: () => void
}) {
  const changeScopes = useChangeIntegrationScopes()
  const grantableScopes = useGrantableScopes()
  const canGrantWrite = integration.allows_write_scopes
  const currentScopes: IntegrationScopeType[] = [
    REQUIRED_SCOPE,
    ...(integration.scopes ?? []).filter((scope) => scope !== REQUIRED_SCOPE),
  ]
  const [chosen, setChosen] = useState<IntegrationScopeType[]>(() =>
    currentScopes.filter((scope) => scope !== REQUIRED_SCOPE),
  )

  // 表示する選択肢。付与できない一覧が未取得のあいだは空(選べない・保存できない)。
  const ready = grantableScopes.isSuccess
  const shownScopes = visibleSelectableScopes(grantableScopes.data ?? [], currentScopes)
  const selectableValues = shownScopes.map((scope) => scope.value).filter((value) =>
    isScopeSelectable(value, { canGrantWrite, granted: currentScopes.includes(value) }),
  )
  const allSelected = selectableValues.length > 0 && selectableValues.every((value) => chosen.includes(value))
  // 送信する許可内容(必須 + 選んだもののうち選べるもの)
  const effective: IntegrationScopeType[] = [
    REQUIRED_SCOPE,
    ...shownScopes.map((scope) => scope.value).filter((value) => chosen.includes(value) && selectableValues.includes(value)),
  ]
  const changed = ready && !isSameScopeSet(effective, currentScopes)

  const toggleScope = (scope: IntegrationScopeType) => {
    setChosen((prev) => (prev.includes(scope) ? prev.filter((s) => s !== scope) : [...prev, scope]))
  }

  const toggleAll = () => {
    setChosen(allSelected ? [] : selectableValues)
  }

  const scopeErrors = fieldErrors(changeScopes.error, ['scopes', 'scopes.*'] as const)
  const generalError = isOnlyScopeValidation(changeScopes.error) ? null : scopeErrors.rest

  const handleOpenChange = (open: boolean) => {
    if (open) return
    changeScopes.reset()
    onClose()
  }

  const handleSave = () =>
    changeScopes
      .mutateAsync({ id: integration.id, scopes: effective })
      .then(() => {
        notify.success(`${integration.client_name}の許可する操作を変更しました`)
      })

  return (
    <ConfirmActionDialog
      open
      onOpenChange={handleOpenChange}
      title="許可する操作を変更"
      description={
        <>
          <span className="block">「{integration.client_name}」が行える操作を変更します。</span>
          <span className="mt-2 block">変更はすぐ反映されます。AIアプリ側の表示には再接続が必要な場合があります。</span>
        </>
      }
      confirmLabel="保存"
      confirmVariant="primary"
      confirmDisabled={!changed}
      isPending={changeScopes.isPending}
      onConfirm={handleSave}
      error={generalError}
    >
      {grantableScopes.isPending ? (
        <LoadingState label="付与できる操作を読み込み中..." />
      ) : grantableScopes.isError ? (
        <ErrorMessage error={grantableScopes.error} fallback="付与できる操作を取得できませんでした。" />
      ) : (
        <fieldset className="flex flex-col gap-3">
          <div className="flex items-center justify-between">
            <legend className="text-sm font-medium text-foreground">許可する操作</legend>
            <label className="flex items-center gap-2 text-sm text-foreground">
              <Checkbox checked={allSelected} disabled={selectableValues.length === 0} onCheckedChange={toggleAll} />
              すべて選択
            </label>
          </div>
          <div className="grid gap-2">
            <label className="flex items-center gap-2 text-sm text-foreground">
              <Checkbox checked disabled />
              <span>
                {SCOPE_LABELS[REQUIRED_SCOPE]}
                <span className="ml-2 text-xs text-muted-foreground">(必須・外せません)</span>
              </span>
            </label>
            {shownScopes.map((scope) => {
              const selectable = selectableValues.includes(scope.value)
              const note = scopeNote(scope.value)
              return (
                <Fragment key={scope.value}>
                  <label className="flex items-center gap-2 text-sm text-foreground">
                    <Checkbox
                      checked={chosen.includes(scope.value)}
                      disabled={!selectable}
                      onCheckedChange={() => toggleScope(scope.value)}
                    />
                    <span>
                      {scope.label}
                      {!selectable && <span className="ml-2 text-xs text-muted-foreground">(未検証のため選べません)</span>}
                    </span>
                  </label>
                  {note && <p className="ml-6 text-xs text-warning">{note}</p>}
                </Fragment>
              )
            })}
          </div>
          {scopeErrors.ofAny('scopes').map((message) => (
            <p key={message} className="text-sm text-destructive">
              {message}
            </p>
          ))}
        </fieldset>
      )}
      {ready && !changed && <p className="mt-3 text-xs text-muted-foreground">許可する操作を変えると保存できます。</p>}
    </ConfirmActionDialog>
  )
}
