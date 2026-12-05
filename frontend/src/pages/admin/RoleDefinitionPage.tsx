import { useEffect, useMemo, useState } from "react";
import { useSearchParams } from "react-router-dom";
import { Badge } from "../../components/Badge/Badge";
import { Button } from "../../components/Button/Button";
import { Card } from "../../components/Card/Card";
import { ClickableTableRow } from "../../components/ClickableTableRow/ClickableTableRow";
import { EmptyState } from "../../components/EmptyState/EmptyState";
import { ErrorMessage } from "../../components/ErrorMessage/ErrorMessage";
import { FormActions } from "../../components/FormActions/FormActions";
import { FormField } from "../../components/FormField/FormField";
import { FormLayout } from "../../components/FormLayout/FormLayout";
import { FormSection } from "../../components/FormSection/FormSection";
import { PageHeader } from "../../components/PageHeader/PageHeader";
import { LoadingState } from "../../components/LoadingState/LoadingState";
import { notify } from "../../lib/notify";
import { Checkbox } from "../../components/ui/checkbox";
import { Input } from "../../components/ui/input";
import { NativeSelect } from "../../components/ui/native-select";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "../../components/ui/dialog";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "../../components/ui/table";
import { RoleAssignmentSection } from "../../components/RoleAssignmentSection/RoleAssignmentSection";
import * as access from "../../hooks/useAccessControl";
import { useUnsavedChangesGuard } from "../../hooks/useUnsavedChangesGuard";
import { fieldErrors } from "../../utils/fieldErrors";
import { permissionResourceLabel } from "../../utils/statusLabels";
import { isRoleDefinitionDirty, type RoleDefinitionValues } from "./roleDefinitionDirty";
import * as userManagement from "../../hooks/useUserManagement";
import type {
  AccessRole,
  Feature,
  RoleAssignment,
  RoleDefinitionInput,
} from "../../api/accessControl";
import type { ManagedGroup } from "../../api/userManagement";

/**
 * ロール定義ページ(OOUI: Role起点)。
 *
 * ロール一覧から選択したロールの基本情報・Permission構成・Feature構成をまとめて編集する。
 * `UserManagementAccessPage`の`section="access"`にあった機能タブ起点のRole操作
 * (作成・複製・Permission編集)をロール起点に組み替えたもの。
 */
export function RoleDefinitionPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const selectedRoleId = searchParams.get("roleId") ?? "";

  const roles = access.useAccessRoles();
  const permissions = access.usePermissions();
  const features = access.useFeatures();
  const assignments = access.useRoleAssignments();
  const groups = userManagement.useManagedGroups();

  const createRole = access.useCreateRole();
  const cloneRole = access.useCloneRole();
  const updateRoleDefinition = access.useUpdateRoleDefinition();
  const createAssignment = access.useCreateRoleAssignment();
  const updateAssignment = access.useUpdateRoleAssignment();
  const removeAssignment = access.useRemoveRoleAssignment();

  const [createDialogOpen, setCreateDialogOpen] = useState(false);
  const [createMode, setCreateMode] = useState<"create" | "clone">("create");
  const { of: createOf, rest: createRest } = fieldErrors(
    createMode === "clone" ? cloneRole.error : createRole.error,
    CREATE_ERROR_KEYS,
  );
  const [roleForm, setRoleForm] = useState({
    code: "",
    name: "",
    description: "",
  });

  const selectedRole = useMemo(
    () => roles.data?.find((role) => String(role.id) === selectedRoleId),
    [roles.data, selectedRoleId],
  );

  const selectRole = (role: AccessRole) => {
    setSearchParams(
      (params) => {
        const next = new URLSearchParams(params);
        next.set("roleId", String(role.id));
        return next;
      },
      { replace: true },
    );
  };

  const openCreateDialog = () => {
    setCreateMode("create");
    setRoleForm({ code: "", name: "", description: "" });
    setCreateDialogOpen(true);
  };
  const openCloneDialog = () => {
    if (!selectedRole) return;
    setCreateMode("clone");
    setRoleForm({ code: "", name: "", description: "" });
    setCreateDialogOpen(true);
  };

  const queries = [roles, permissions, features, assignments, groups];
  const header = (
    <PageHeader description="ロールを選択して、名称・状態・Permission・Feature構成・割当グループを編集します。" />
  );
  if (queries.some((query) => query.isLoading))
    return (
      <div className="space-y-6">
        {header}
        <LoadingState />
      </div>
    );
  const loadError = queries.find((query) => query.error)?.error;
  if (loadError)
    return (
      <div className="space-y-6">
        {header}
        <ErrorMessage error={loadError} fallback="ロール定義の取得に失敗しました。" />
      </div>
    );

  return (
    <div className="space-y-6">
      {header}

      <Card
        title="ロール一覧"
        actions={<Button onClick={openCreateDialog}>新規作成</Button>}
      >
        {(roles.data ?? []).length === 0 ? (
          <EmptyState
            title="ロールはまだありません。"
            description="「新規作成」からロールを作成できます。"
            action={<Button onClick={openCreateDialog}>新規作成</Button>}
          />
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="whitespace-normal min-w-48">名称</TableHead>
                <TableHead>コード</TableHead>
                <TableHead>状態</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {roles.data?.map((role) => (
                <ClickableTableRow
                  key={role.id}
                  onRowClick={() => selectRole(role)}
                  rowLabel={`${role.name}の詳細を開く`}
                >
                  <TableCell className="whitespace-normal min-w-48 font-medium text-foreground">
                    {role.name}
                  </TableCell>
                  <TableCell>{role.code}</TableCell>
                  <TableCell>
                    <Badge tone={role.status === "active" ? "success" : "neutral"}>
                      {role.status === "active" ? "有効" : "廃止"}
                    </Badge>
                  </TableCell>
                </ClickableTableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>

      {/*
        Pattern exception:
        ロールの新規作成・複製をDialogで実装する。

        Reason:
        入力項目がコード・名称・説明の3項目のみで、作成/複製後も現在の一覧コンテキストを
        維持する価値が高いため。
      */}
      <Dialog open={createDialogOpen} onOpenChange={setCreateDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {createMode === "clone" ? "ロールを複製" : "ロールを作成"}
            </DialogTitle>
            <DialogDescription>
              {createMode === "clone"
                ? `${selectedRole?.name ?? ""}を複製元として、新しいロールを作成します。`
                : "新しいロールのコード・名称・説明を入力してください。"}
            </DialogDescription>
          </DialogHeader>
          <div>
            <FormField label="ロールコード" htmlFor="role-form-code" required error={createOf("code")}>
              <Input
                id="role-form-code"
                value={roleForm.code}
                onChange={(e) =>
                  setRoleForm({ ...roleForm, code: e.target.value })
                }
              />
            </FormField>
            <FormField label="ロール名" htmlFor="role-form-name" required error={createOf("name")}>
              <Input
                id="role-form-name"
                value={roleForm.name}
                onChange={(e) =>
                  setRoleForm({ ...roleForm, name: e.target.value })
                }
              />
            </FormField>
            <FormField label="説明(任意)" htmlFor="role-form-description" error={createOf("description")}>
              <Input
                id="role-form-description"
                value={roleForm.description}
                onChange={(e) =>
                  setRoleForm({ ...roleForm, description: e.target.value })
                }
              />
            </FormField>
          </div>
          {(!roleForm.code || !roleForm.name) && (
            <p className="text-xs text-muted-foreground">
              ロールコードと名称を入力してください。
            </p>
          )}
          {createRest != null && <ErrorMessage error={createRest} />}
          <DialogFooter>
            <Button
              variant="secondary"
              onClick={() => setCreateDialogOpen(false)}
            >
              キャンセル
            </Button>
            <Button
              disabled={!roleForm.code || !roleForm.name}
              isLoading={
                createMode === "clone"
                  ? cloneRole.isPending
                  : createRole.isPending
              }
              onClick={() => {
                const input = {
                  code: roleForm.code,
                  name: roleForm.name,
                  description: roleForm.description || undefined,
                };
                if (createMode === "clone" && selectedRole) {
                  cloneRole.mutate(
                    { id: selectedRole.id, input },
                    {
                      onSuccess: () => {
                        setCreateDialogOpen(false);
                        notify.success("ロールを複製しました");
                      },
                    },
                  );
                } else {
                  createRole.mutate(input, {
                    onSuccess: () => {
                      setCreateDialogOpen(false);
                      notify.success("ロールを作成しました");
                    },
                  });
                }
              }}
            >
              {createMode === "clone" ? "複製する" : "作成"}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {selectedRole && (
        <RoleDetail
          role={selectedRole}
          permissions={permissions.data ?? []}
          allFeatures={features.data ?? []}
          roles={roles.data ?? []}
          groups={groups.data ?? []}
          roleGroupAssignments={
            assignments.data?.filter(
              (assignment) =>
                assignment.subject_type === "group" &&
                assignment.role_id === selectedRole.id &&
                assignment.status === "active",
            ) ?? []
          }
          updateRoleDefinition={updateRoleDefinition}
          createAssignment={createAssignment}
          updateAssignment={updateAssignment}
          removeAssignment={removeAssignment}
          onClone={openCloneDialog}
        />
      )}
    </div>
  );
}

const CREATE_ERROR_KEYS = ["code", "name", "description"] as const;

const DEFINITION_ERROR_KEYS = [
  "name",
  "description",
  "status",
  "permission_ids",
  "permission_ids.*",
  "feature_ids",
  "feature_ids.*",
] as const;

const roleToValues = (role: AccessRole): RoleDefinitionValues => ({
  name: role.name,
  description: role.description ?? "",
  status: role.status,
  permissionIds: role.permissions.map((permission) => permission.id),
  featureIds: role.features.map((feature) => feature.id),
});

const sameIds = (a: number[], b: number[]) =>
  a.length === b.length && [...a].sort().join(",") === [...b].sort().join(",");

/** 比べる元(読み込んだ値、保存後は送った値)と画面の値を比べ、変更した項目だけの本文を作る。 */
function buildRoleDefinitionChanges(
  base: RoleDefinitionValues,
  basic: { name: string; description: string; status: string },
  permissionIds: number[],
  featureIds: number[],
) {
  const input: RoleDefinitionInput = {};
  if (basic.name !== base.name) input.name = basic.name;
  if (basic.description !== base.description)
    input.description = basic.description || null;
  if (basic.status !== base.status) input.status = basic.status;
  if (!sameIds(permissionIds, base.permissionIds))
    input.permission_ids = permissionIds;
  if (!sameIds(featureIds, base.featureIds)) input.feature_ids = featureIds;
  return { input, dirty: Object.keys(input).length > 0 };
}

function RoleDetail({
  role,
  permissions,
  allFeatures,
  roles,
  groups,
  roleGroupAssignments,
  updateRoleDefinition,
  createAssignment,
  updateAssignment,
  removeAssignment,
  onClone,
}: {
  role: AccessRole;
  permissions: Array<{
    id: number;
    resource: string;
    action: string;
    description: string | null;
  }>;
  allFeatures: Feature[];
  roles: AccessRole[];
  groups: ManagedGroup[];
  roleGroupAssignments: RoleAssignment[];
  updateRoleDefinition: ReturnType<typeof access.useUpdateRoleDefinition>;
  createAssignment: ReturnType<typeof access.useCreateRoleAssignment>;
  updateAssignment: ReturnType<typeof access.useUpdateRoleAssignment>;
  removeAssignment: ReturnType<typeof access.useRemoveRoleAssignment>;
  onClone: () => void;
}) {
  const [basicForm, setBasicForm] = useState({
    id: role.id,
    name: role.name,
    description: role.description ?? "",
    status: role.status,
  });
  const [selectedPermissions, setSelectedPermissions] = useState<number[]>(
    role.permissions.map((permission) => permission.id),
  );
  const [selectedFeatureIds, setSelectedFeatureIds] = useState<number[]>(
    role.features.map((feature) => feature.id),
  );

  // 保存して留まる画面: 保存に成功したら比べる元を「送った値」にする(再取得を待たない)。
  const [savedBase, setSavedBase] = useState<RoleDefinitionValues | null>(null);

  if (basicForm.id !== role.id) {
    setSavedBase(null);
    setBasicForm({
      id: role.id,
      name: role.name,
      description: role.description ?? "",
      status: role.status,
    });
    setSelectedPermissions(role.permissions.map((permission) => permission.id));
    setSelectedFeatureIds(role.features.map((feature) => feature.id));
  }

  const { reset: resetDefinitionError } = updateRoleDefinition;
  useEffect(() => {
    resetDefinitionError();
  }, [role.id, resetDefinitionError]);

  const base = savedBase ?? roleToValues(role);
  const changes = buildRoleDefinitionChanges(
    base,
    basicForm,
    selectedPermissions,
    selectedFeatureIds,
  );
  const currentValues: RoleDefinitionValues = {
    name: basicForm.name,
    description: basicForm.description,
    status: basicForm.status,
    permissionIds: selectedPermissions,
    featureIds: selectedFeatureIds,
  };
  const dirty = basicForm.id === role.id && isRoleDefinitionDirty(base, currentValues);
  useUnsavedChangesGuard(dirty, {
    // パスが変わる移動と、roleId が変わる移動(ロールの切り替え)を止める。
    blockOn: (current, next) =>
      current.pathname !== next.pathname ||
      new URLSearchParams(current.search).get("roleId") !==
        new URLSearchParams(next.search).get("roleId"),
  });
  const {
    of: definitionOf,
    ofAny: definitionOfAny,
    rest: submitError,
  } = fieldErrors(updateRoleDefinition.error, DEFINITION_ERROR_KEYS);
  const permissionIdsError = definitionOfAny("permission_ids");
  const featureIdsError = definitionOfAny("feature_ids");

  const permissionGroups = useMemo(
    () =>
      Object.entries(
        permissions.reduce<Record<string, typeof permissions>>(
          (result, permission) => {
            (result[permission.resource] ??= []).push(permission);
            return result;
          },
          {},
        ),
      ),
    [permissions],
  );

  const toggleFeature = (featureId: number, checked: boolean) => {
    setSelectedFeatureIds((current) =>
      checked
        ? [...current, featureId]
        : current.filter((id) => id !== featureId),
    );
  };

  return (
    <Card
      title={role.name}
      actions={
        <Button variant="secondary" onClick={onClone}>
          このロールを複製
        </Button>
      }
    >
      <FormLayout>
        <FormSection title="基本情報">
          <FormField
            label="ロール名"
            htmlFor="role-basic-name"
            error={definitionOf("name")}
          >
            <Input
              id="role-basic-name"
              value={basicForm.name}
              onChange={(e) =>
                setBasicForm({ ...basicForm, name: e.target.value })
              }
            />
          </FormField>
          <FormField
            label="説明"
            htmlFor="role-basic-description"
            error={definitionOf("description")}
          >
            <Input
              id="role-basic-description"
              value={basicForm.description}
              onChange={(e) =>
                setBasicForm({ ...basicForm, description: e.target.value })
              }
            />
          </FormField>
          <FormField
            label="状態"
            htmlFor="role-basic-status"
            error={definitionOf("status")}
            description={
              role.is_system
                ? "システム標準ロールのため状態は変更できません。"
                : undefined
            }
          >
            <NativeSelect
              id="role-basic-status"
              disabled={role.is_system}
              value={basicForm.status}
              onChange={(e) =>
                setBasicForm({ ...basicForm, status: e.target.value })
              }
            >
              <option value="active">有効</option>
              <option value="inactive">廃止</option>
            </NativeSelect>
          </FormField>
        </FormSection>

        <FormSection title="アクセス権限">
          <div className="mb-4 grid gap-3">
            {permissionGroups.map(([resource, items]) => (
              <fieldset className="rounded-md border p-3" key={resource}>
                <legend className="px-1 text-sm font-medium">{permissionResourceLabel(resource)}</legend>
                {items.map((permission) => (
                  <label className="flex gap-2 text-sm" key={permission.id}>
                    <Checkbox
                      checked={selectedPermissions.includes(permission.id)}
                      onCheckedChange={(checked) =>
                        setSelectedPermissions((current) =>
                          checked === true
                            ? [...current, permission.id]
                            : current.filter((id) => id !== permission.id),
                        )
                      }
                    />
                    <span>
                      {permission.action}
                      {permission.description && (
                        <span className="block text-xs text-muted-foreground">
                          {permission.description}
                        </span>
                      )}
                    </span>
                  </label>
                ))}
              </fieldset>
            ))}
            {permissionGroups.length === 0 && (
              <EmptyState title="Permissionはまだありません。" />
            )}
          </div>
          {permissionIdsError.map((message) => (
            <p className="mb-4 text-xs text-destructive" key={message}>
              {message}
            </p>
          ))}
        </FormSection>

        <FormSection title="Feature構成">
          {allFeatures.length === 0 ? (
            <EmptyState title="Featureはまだありません。" />
          ) : (
            <div className="mb-4 space-y-2">
              {allFeatures.map((feature) => (
                <div key={feature.id}>
                  <label className="flex items-center gap-2 text-sm">
                    <Checkbox
                      checked={selectedFeatureIds.includes(feature.id)}
                      onCheckedChange={(checked) =>
                        toggleFeature(feature.id, checked === true)
                      }
                    />
                    <span className="font-medium">{feature.name}</span>
                  </label>
                  {(feature.children ?? []).length > 0 && (
                    <div className="ml-6 mt-1 space-y-1">
                      {feature.children?.map((child) => (
                        <label
                          className="flex items-center gap-2 text-sm"
                          key={child.id}
                        >
                          <Checkbox
                            checked={selectedFeatureIds.includes(child.id)}
                            onCheckedChange={(checked) =>
                              toggleFeature(child.id, checked === true)
                            }
                          />
                          <span>{child.name}</span>
                        </label>
                      ))}
                    </div>
                  )}
                </div>
              ))}
            </div>
          )}
          {featureIdsError.map((message) => (
            <p className="mb-4 text-xs text-destructive" key={message}>
              {message}
            </p>
          ))}
          {!basicForm.name && (
            <p className="mb-2 text-xs text-muted-foreground">
              ロール名を入力してください。
            </p>
          )}
          {submitError != null && <ErrorMessage error={submitError} />}
          <FormActions>
            <Button
              isLoading={updateRoleDefinition.isPending}
              disabled={!dirty || !basicForm.name}
              onClick={() =>
                updateRoleDefinition.mutate(
                  { roleId: role.id, input: changes.input },
                  {
                    onSuccess: () => {
                      setSavedBase(currentValues);
                      notify.success("ロールの定義を保存しました");
                    },
                  },
                )
              }
            >
              保存
            </Button>
          </FormActions>
        </FormSection>
      </FormLayout>

      <div className="mt-6">
        <RoleAssignmentSection
          mode="pick-group"
          title="割当グループ"
          roles={roles}
          groups={groups}
          assignments={roleGroupAssignments}
          fixedRoleId={role.id}
          createAssignment={createAssignment}
          updateAssignment={updateAssignment}
          removeAssignment={removeAssignment}
        />
      </div>
    </Card>
  );
}
