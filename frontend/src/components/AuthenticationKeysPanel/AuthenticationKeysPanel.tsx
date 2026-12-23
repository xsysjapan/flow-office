import { useState } from 'react'
import type { AuthenticationKey, AuthenticationKeyStatus, AuthenticationKeyType } from '../../api/types'
import {
  useAuthenticationKeysForUser,
  useDeleteAuthenticationKey,
  useDisableAuthenticationKey,
  useEnableAuthenticationKey,
  useIssueAuthenticationKey,
} from '../../hooks/useAuthenticationKeys'
import { notify } from '../../lib/notify'
import { Badge } from '../Badge/Badge'
import { Button } from '../Button/Button'
import { ConfirmActionDialog } from '../ConfirmActionDialog/ConfirmActionDialog'
import { EmptyState } from '../EmptyState/EmptyState'
import { ErrorMessage } from '../ErrorMessage/ErrorMessage'
import { fieldErrors } from '../../utils/fieldErrors'
import { FormField } from '../FormField/FormField'
import { LoadingState } from '../LoadingState/LoadingState'
import { Input } from '../ui/input'
import { NativeSelect } from '../ui/native-select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../ui/table'

const KEY_TYPE_LABELS: Record<AuthenticationKeyType, string> = {
  nfc_uid: 'ICカード(NFC UID)',
  employee_card_id: '社員証ID',
  qr_code: 'QRコード',
  barcode: 'バーコード',
  fingerprint_external_id: '指紋(外部認証端末ID)',
  face_recognition_external_id: '顔認証(外部認証端末ID)',
  fido_credential: 'FIDOクレデンシャル',
  bluetooth_device_id: 'Bluetooth端末ID',
  external_system_user_id: '外部システムユーザーID',
  custom: 'その他',
}

const KEY_STATUS_TONE: Record<AuthenticationKeyStatus, 'success' | 'neutral'> = {
  active: 'success',
  disabled: 'neutral',
}

const KEY_STATUS_LABELS: Record<AuthenticationKeyStatus, string> = {
  active: '有効',
  disabled: '無効',
}

export interface AuthenticationKeysPanelProps {
  userId: string
}

/**
 * UC-K001〜UC-K003: ICカード・指紋等の認証キーを本人または管理者代理で登録・無効化・有効化・削除する。
 * カードの生UID・指紋テンプレート自体はサーバーに保存せず、外部認証端末から読み取った
 * 値(raw_key_value)をサーバー側でハッシュ化して保持する(docs/24-usecases-authentication-keys.md)。
 */
export function AuthenticationKeysPanel({ userId }: AuthenticationKeysPanelProps) {
  const { data: keys, isLoading, error } = useAuthenticationKeysForUser(userId)
  const issueKey = useIssueAuthenticationKey()

  const [isFormOpen, setIsFormOpen] = useState(false)
  const [keyType, setKeyType] = useState<AuthenticationKeyType>('nfc_uid')
  const [displayName, setDisplayName] = useState('')
  const [rawKeyValue, setRawKeyValue] = useState('')

  const resetForm = () => {
    setKeyType('nfc_uid')
    setDisplayName('')
    setRawKeyValue('')
  }

  const handleIssue = () => {
    issueKey.mutate(
      { user_id: userId, key_type: keyType, display_name: displayName, raw_key_value: rawKeyValue },
      {
        onSuccess: () => {
          notify.success(`認証キー「${displayName}」を発行しました`)
          resetForm()
          setIsFormOpen(false)
        },
      },
    )
  }

  if (isLoading) return <LoadingState />
  if (error) return <ErrorMessage error={error} fallback="認証キーの取得に失敗しました。" />

  const list = keys ?? []
  // 入力欄は発行フォームを開いているときだけ描かれる。
  const { of, rest } = fieldErrors(
    issueKey.error,
    isFormOpen ? (['key_type', 'display_name', 'raw_key_value'] as const) : ([] as const),
  )

  return (
    <div>
      <div className="mb-3 flex items-center justify-between">
        <h3 className="text-sm font-semibold text-foreground">認証キー(ICカード・指紋等)</h3>
        <Button size="sm" variant={isFormOpen ? 'secondary' : 'primary'} onClick={() => setIsFormOpen((v) => !v)}>
          {isFormOpen ? '閉じる' : '新規発行'}
        </Button>
      </div>

      {rest != null && <ErrorMessage error={rest} />}

      {isFormOpen && (
        <div className="mb-4 rounded-md border border-border p-4">
          <div className="grid gap-3 sm:grid-cols-2">
            <FormField label="種別" htmlFor="auth-key-form-type" required error={of('key_type')}>
              <NativeSelect
                id="auth-key-form-type"
                value={keyType}
                onChange={(e) => setKeyType(e.target.value as AuthenticationKeyType)}
              >
                {Object.entries(KEY_TYPE_LABELS).map(([value, label]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </NativeSelect>
            </FormField>
            <FormField label="表示名" htmlFor="auth-key-form-name" required error={of('display_name')}>
              <Input
                id="auth-key-form-name"
                value={displayName}
                onChange={(e) => setDisplayName(e.target.value)}
                placeholder="例: 本社ICカード"
              />
            </FormField>
          </div>
          <FormField
            label="読み取った値(カードUID・外部認証端末IDなど)"
            htmlFor="auth-key-form-raw-value"
            required
            error={of('raw_key_value')}
          >
            <Input
              id="auth-key-form-raw-value"
              value={rawKeyValue}
              onChange={(e) => setRawKeyValue(e.target.value)}
              placeholder="外部端末・カードリーダーで読み取った値を入力"
            />
          </FormField>
          <p className="mb-3 text-xs text-muted-foreground">
            この値はサーバーに生のまま保存されず、ハッシュ化されます。登録後は値を変更できません。不要になったキーは削除します(削除後も同じ値は新しく登録できます)。
          </p>
          <Button
            isLoading={issueKey.isPending}
            disabled={!displayName || !rawKeyValue}
            onClick={handleIssue}
          >
            発行する
          </Button>
        </div>
      )}

      {list.length === 0 ? (
        <EmptyState title="登録済みの認証キーはまだありません。" />
      ) : (
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead className="whitespace-normal min-w-48">表示名</TableHead>
              <TableHead>種別</TableHead>
              <TableHead>状態</TableHead>
              <TableHead>登録日</TableHead>
              <TableHead>操作</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.map((key) => (
              <TableRow key={key.id}>
                <TableCell className="whitespace-normal min-w-48 font-medium text-foreground">{key.display_name}</TableCell>
                <TableCell className="text-muted-foreground">{KEY_TYPE_LABELS[key.key_type]}</TableCell>
                <TableCell>
                  <Badge tone={KEY_STATUS_TONE[key.status]}>{KEY_STATUS_LABELS[key.status]}</Badge>
                </TableCell>
                <TableCell className="text-muted-foreground">
                  {key.registered_at ? new Date(key.registered_at).toLocaleDateString('ja-JP') : '-'}
                </TableCell>
                <TableCell>
                  <div className="flex flex-wrap items-center gap-2">
                    {key.status === 'active' ? (
                      <DisableAuthenticationKeyDialog authKey={key} userId={userId} />
                    ) : (
                      <EnableAuthenticationKeyButton authKey={key} userId={userId} />
                    )}
                    <DeleteAuthenticationKeyDialog authKey={key} userId={userId} />
                  </div>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
    </div>
  )
}

function DisableAuthenticationKeyDialog({ authKey, userId }: { authKey: AuthenticationKey; userId: string }) {
  const disableKey = useDisableAuthenticationKey()

  return (
    <ConfirmActionDialog
      triggerLabel="無効化する"
      triggerVariant="secondary"
      title="認証キーを無効化しますか?"
      description={`「${authKey.display_name}」を無効化します。無効化中はこのキーで打刻・認証できません。「有効化する」で元に戻せます。`}
      confirmLabel="無効化する"
      isPending={disableKey.isPending}
      error={disableKey.error}
      onOpenChange={(open) => {
        if (open) disableKey.reset()
      }}
      onConfirm={() =>
        disableKey.mutate(
          { id: authKey.id, userId },
          { onSuccess: () => notify.success(`認証キー「${authKey.display_name}」を無効化しました`) },
        )
      }
    />
  )
}

function EnableAuthenticationKeyButton({ authKey, userId }: { authKey: AuthenticationKey; userId: string }) {
  const enableKey = useEnableAuthenticationKey()

  return (
    <>
      <Button
        size="sm"
        variant="secondary"
        isLoading={enableKey.isPending}
        onClick={() =>
          enableKey.mutate(
            { id: authKey.id, userId },
            { onSuccess: () => notify.success(`認証キー「${authKey.display_name}」を有効化しました`) },
          )
        }
      >
        有効化する
      </Button>
      {enableKey.error && <ErrorMessage error={enableKey.error} />}
    </>
  )
}

function DeleteAuthenticationKeyDialog({ authKey, userId }: { authKey: AuthenticationKey; userId: string }) {
  const deleteKey = useDeleteAuthenticationKey()

  return (
    <ConfirmActionDialog
      triggerLabel="削除する"
      triggerVariant="danger"
      title="認証キーを削除しますか?"
      description={`「${authKey.display_name}」を一覧から削除します。削除すると打刻・認証に使えず、有効化もできません。監査記録として操作履歴は残ります。同じ値は新しく登録し直せます。`}
      confirmLabel="削除する"
      confirmVariant="danger"
      isPending={deleteKey.isPending}
      error={deleteKey.error}
      onOpenChange={(open) => {
        if (open) deleteKey.reset()
      }}
      onConfirm={() =>
        deleteKey.mutate(
          { id: authKey.id, userId },
          { onSuccess: () => notify.success(`認証キー「${authKey.display_name}」を削除しました`) },
        )
      }
    />
  )
}
