import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { describe, expect, it, vi } from "vitest";
import type { User } from "../../api/types";
import { AuthContext, type AuthContextValue } from "../../auth/AuthContext";
import { AdminLayout } from "./AdminLayout";
import { adminNavGroups } from "./adminNavGroups";

const mockUser: User = {
  id: "user-1",
  name: "山田 太郎",
  email: "yamada@example.com",
  department: "開発部",
  job_title: null,
  employment_status: "active",
  last_login_at: null,
  effective_features: ["administration.users", "administration.settings", "attendance.entry", "attendance.timesheet", "workflow.requests", "paid_leave.requests", "backoffice.expenses"],
  effective_permissions: adminNavGroups.flatMap((group) => group.items.flatMap((item) => [item.permission, ...(item.permissions ?? [])].filter((permission): permission is string => Boolean(permission)))),
};

function renderLayout(user: User = mockUser, initialPath = "/admin") {
  const authValue: AuthContextValue = {
    user,
    status: "authenticated",
    login: vi.fn(),
    completeLogin: vi.fn(),
    applySession: vi.fn(),
    logout: vi.fn(),
  };

  return render(
    <AuthContext.Provider value={authValue}>
      <MemoryRouter initialEntries={[initialPath]}>
        <Routes>
          <Route path="/admin" element={<AdminLayout />}>
            <Route index element={<p>管理メニューの中身</p>} />
            <Route path="paid-leave/schedule" element={<p>付与予定の中身</p>} />
            <Route path="users/:id" element={<p>利用者詳細の中身</p>} />
          </Route>
        </Routes>
      </MemoryRouter>
    </AuthContext.Provider>,
  );
}

describe("AdminLayout", () => {
  it("separates HR operations from system access management", () => {
    const humanResources = adminNavGroups.find(
      (group) => group.label === "人事・組織",
    );
    const system = adminNavGroups.find((group) => group.label === "システム");

    expect(humanResources?.items.map((item) => item.label)).toEqual([
      "ユーザー",
      "グループ",
      "所属変更",
      "人事データ連携",
    ]);
    expect(system?.items.map((item) => item.label)).toEqual(
      expect.arrayContaining([
        "ロール管理",
        "ID・管理元設定",
        "グループ種別",
      ]),
    );
  });

  it("switches between the menu button and the sidebar at the xl breakpoint", () => {
    const { container } = renderLayout();

    const root = container.querySelector(".xl\\:flex-row");
    expect(root).not.toBeNull();
    expect(container.querySelector(".xl\\:hidden")).not.toBeNull();
    expect(container.querySelector("aside")).toHaveClass("hidden", "xl:block");
    expect(container.innerHTML).not.toMatch(/\bsm:(flex-row|hidden|block)\b/);
  });

  it("shows the routed content and sidebar links for an admin user", () => {
    renderLayout();

    expect(screen.getByText("管理メニューの中身")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "ユーザー" })).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "グループ" })).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "所属変更" })).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "ロール管理" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "グループ種別" }),
    ).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "申請種別" })).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "監査ログ" })).toBeInTheDocument();
  });

  it("shows only human-resources sections from effective access", () => {
    renderLayout({ ...mockUser, effective_features: ["administration.users"], effective_permissions: ["user.view", "group.view", "group.change.schedule", "external_hr.import"] });

    expect(screen.getByRole("link", { name: "ユーザー" })).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "グループ" })).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "人事データ連携" }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "ロール管理" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "ID・管理元設定" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "グループ種別" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "申請種別" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "監査ログ" }),
    ).not.toBeInTheDocument();
  });

  it("shows 採番ルール設定 for a user with only the asset.manage permission (no asset feature)", () => {
    renderLayout({ ...mockUser, effective_features: ["attendance.entry"], effective_permissions: ["asset.manage"] });

    expect(screen.getByRole("link", { name: "採番ルール設定" })).toBeInTheDocument();
  });

  it("shows AI連携の設定 for a user with system_settings.read", () => {
    renderLayout({ ...mockUser, effective_features: ["administration.settings"], effective_permissions: ["system_settings.read"] });

    expect(screen.getByRole("link", { name: "AI連携の設定" })).toBeInTheDocument();
  });

  it("shows AI連携の設定 without the mcp_client.manage permission (the link to the OAuth2 client screen is page-level only)", () => {
    renderLayout({ ...mockUser, effective_features: ["administration.settings"], effective_permissions: ["system_settings.read", "audit_log.view"] });

    expect(screen.getByRole("link", { name: "AI連携の設定" })).toBeInTheDocument();
  });

  it("hides AI連携の設定 without the system_settings.read permission", () => {
    renderLayout({ ...mockUser, effective_features: ["administration.settings"], effective_permissions: ["audit_log.view", "mcp_client.trust"] });

    expect(screen.queryByRole("link", { name: "AI連携の設定" })).not.toBeInTheDocument();
  });

  it("shows 連携管理 for a user with the integration.manage permission", () => {
    renderLayout({ ...mockUser, effective_features: ["administration.settings"], effective_permissions: ["integration.manage"] });

    expect(screen.getByRole("link", { name: "連携管理" })).toBeInTheDocument();
  });

  it("hides 連携管理 without the integration.manage permission", () => {
    renderLayout({ ...mockUser, effective_features: ["administration.settings"], effective_permissions: ["device.manage"] });

    expect(screen.queryByRole("link", { name: "連携管理" })).not.toBeInTheDocument();
  });

  it("hides 採番ルール設定 without the asset.manage permission", () => {
    renderLayout({ ...mockUser, effective_features: ["attendance.entry"], effective_permissions: ["user.view"] });

    expect(screen.queryByRole("link", { name: "採番ルール設定" })).not.toBeInTheDocument();
  });

  it("keeps 有給休暇 active on the paid-leave schedule page while other items stay inactive", () => {
    renderLayout(mockUser, "/admin/paid-leave/schedule");

    expect(screen.getByRole("link", { name: "有給休暇" })).toHaveAttribute("aria-current", "page");
    expect(screen.getByRole("link", { name: "ユーザー" })).not.toHaveAttribute("aria-current");
    expect(screen.getByRole("link", { name: "勤務形態" })).not.toHaveAttribute("aria-current");
  });

  it("keeps ユーザー active on a user detail page", () => {
    renderLayout(mockUser, "/admin/users/u1");

    expect(screen.getByRole("link", { name: "ユーザー" })).toHaveAttribute("aria-current", "page");
    expect(screen.getByRole("link", { name: "グループ" })).not.toHaveAttribute("aria-current");
  });

  it("does not activate other items on the 管理メニュー top page", () => {
    renderLayout(mockUser, "/admin");

    expect(screen.getByRole("link", { name: "ユーザー" })).not.toHaveAttribute("aria-current");
    expect(screen.getByRole("link", { name: "有給休暇" })).not.toHaveAttribute("aria-current");
  });

  it("has a link back to the main app", () => {
    renderLayout();

    expect(
      screen.getByRole("link", { name: /アプリに戻る/ }),
    ).toBeInTheDocument();
  });

  it("opens the management navigation from the mobile menu button", async () => {
    const user = userEvent.setup();
    renderLayout();

    await user.click(
      screen.getByRole("button", { name: "管理メニューを開く" }),
    );

    const dialog = screen.getByRole("dialog", { name: "管理メニュー" });
    expect(dialog).toHaveTextContent("人事・組織");
    expect(dialog).toHaveTextContent("グループ種別");
    await user.keyboard("{Escape}");
    expect(
      screen.queryByRole("dialog", { name: "管理メニュー" }),
    ).not.toBeInTheDocument();
  });

  it("shows the 管理メニュー heading only once inside the mobile sheet", async () => {
    const user = userEvent.setup();
    renderLayout();

    await user.click(
      screen.getByRole("button", { name: "管理メニューを開く" }),
    );

    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getAllByText("管理メニュー")).toHaveLength(1);
  });

  it("makes the sheet title a link to the 管理メニュー top page", async () => {
    const user = userEvent.setup();
    renderLayout();

    await user.click(
      screen.getByRole("button", { name: "管理メニューを開く" }),
    );

    const dialog = screen.getByRole("dialog", { name: "管理メニュー" });
    expect(
      within(dialog).getByRole("link", { name: "管理メニュー" }),
    ).toHaveAttribute("href", "/admin");
  });
});
