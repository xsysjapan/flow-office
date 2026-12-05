import { apiFetch } from "./client";
import type { Paginated, User, UserSearchResult } from "./types";

/** user.view Permissionを持つ管理画面向けのユーザー一覧。 */
export interface UserFilters {
  group_id?: string;
  group_type_id?: number;
  external_unlinked?: boolean;
  external_hr?: boolean;
  account_status?: string;
}
export function fetchUsers(
  query?: string,
  perPage?: number,
  filters: UserFilters = {},
  page?: number,
): Promise<Paginated<User>> {
  return apiFetch("/users", {
    query: { q: query, per_page: perPage, page, ...filters },
  });
}

/**
 * 承認者選択(UserPicker)等、一般社員も使う軽量な検索。機微な項目は返らない。
 * `permission`を指定すると、globalスコープで当該Permissionを保有するユーザーのみに
 * 絞り込む(例: 備品貸出申請の承認者を`asset.manage`保有者に絞る)。
 * `ids`を指定すると、そのIDの社員だけを返す(IDから氏名を引く用途。`per_page`省略時は件数ぶん返る)。
 * `matchesAnyScope`を真にすると、`permission`をglobalに加えて承認タスク(approval_task)スコープで
 * 持つ社員も対象にする(承認ルートが通す人と同じ範囲。承認者の選択で使う)。
 */
export function searchUsers(
  query?: string,
  perPage?: number,
  permission?: string,
  ids?: string[],
  matchesAnyScope?: boolean,
): Promise<Paginated<UserSearchResult>> {
  return apiFetch("/users/search", {
    query: {
      q: query,
      per_page: perPage,
      permission,
      ids,
      matches_any_scope: matchesAnyScope,
    },
  });
}

export function fetchUser(id: string): Promise<User> {
  return apiFetch(`/users/${id}`);
}

export interface UserProfileInput {
  name: string;
  email: string | null;
  employee_number: string | null;
  department: string | null;
  job_title: string | null;
  employment_status: string;
  account_status: string;
}

export function createUser(input: UserProfileInput): Promise<User> {
  return apiFetch("/users", { method: "POST", body: input });
}

export function updateUser(
  id: string,
  input: Partial<UserProfileInput>,
): Promise<User> {
  return apiFetch(`/users/${id}`, { method: "PATCH", body: input });
}

/** UC-P002: 有給の自動付与に使う継続勤務期間の基準日として入社日を設定する。 */
export function updateUserHireDate(
  id: string,
  hireDate: string,
): Promise<User> {
  return apiFetch(`/users/${id}/hire-date`, {
    method: "PUT",
    body: { hire_date: hireDate },
  });
}

export function updateUserTerminationDate(
  id: string,
  terminationDate: string | null,
): Promise<User> {
  return apiFetch(`/users/${id}/termination-date`, {
    method: "PUT",
    body: { termination_date: terminationDate },
  });
}

/** 勤怠提出フォロー等の各種フォロー通知の起算日となる利用開始日を設定する。 */
export function updateUserUsageStartDate(
  id: string,
  usageStartDate: string,
): Promise<User> {
  return apiFetch(`/users/${id}/usage-start-date`, {
    method: "PUT",
    body: { usage_start_date: usageStartDate },
  });
}

/** 有給の自動付与(UC-P002)の対象からこの社員を個別に外す/戻す。 */
export function updatePaidLeaveAutoGrantEnabled(
  id: string,
  enabled: boolean,
): Promise<User> {
  return apiFetch(`/users/${id}/paid-leave-auto-grant-enabled`, {
    method: "PUT",
    body: { enabled },
  });
}

/** 特別休暇の自動付与の対象からこの社員を個別に外す/戻す(種別問わず一括)。 */
export function updateSpecialLeaveAutoGrantEnabled(
  id: string,
  enabled: boolean,
): Promise<User> {
  return apiFetch(`/users/${id}/special-leave-auto-grant-enabled`, {
    method: "PUT",
    body: { enabled },
  });
}

/** 利用者詳細のまとめて保存(`PUT /users/{id}/details`)。変更した項目のキーだけを送る。 */
export interface UserDetailsInput {
  profile?: Partial<UserProfileInput>;
  hire_date?: string;
  termination_date?: string | null;
  usage_start_date?: string;
  paid_leave_auto_grant_enabled?: boolean;
  special_leave_auto_grant_enabled?: boolean;
}

export function updateUserDetails(
  id: string,
  input: UserDetailsInput,
): Promise<User> {
  return apiFetch(`/users/${id}/details`, { method: "PUT", body: input });
}
