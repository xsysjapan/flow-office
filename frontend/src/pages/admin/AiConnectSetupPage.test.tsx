import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import * as mcpClientsApi from "../../api/mcpClients";
import { ApiError } from "../../api/client";
import type { CertifiedMcpClient, User } from "../../api/types";
import { AuthContext, type AuthContextValue } from "../../auth/AuthContext";
import { GUIDE_NOTICE } from "../integrations/aiConnectGuides";
import { getMcpEndpointUrl } from "../../lib/mcpEndpoint";
import { notify } from "../../lib/notify";
import { AiConnectSetupPage } from "./AiConnectSetupPage";

vi.mock("../../lib/notify", () => ({ notify: { success: vi.fn() } }));

const certifiedClient: CertifiedMcpClient = {
  client_id: "client-muse",
  client_name: "Muse",
  redirect_host: "muse.example.com",
  trusted_by_user_id: "user-1",
  trusted_by_user_name: "山田 太郎",
  trusted_at: "2026-12-20T09:30:00+09:00",
};

const mockUser: User = {
  id: "user-1",
  name: "山田 太郎",
  email: "yamada@example.com",
  department: "情報システム部",
  job_title: "管理者",
  employment_status: "active",
  last_login_at: null,
  effective_features: ["administration.settings"],
  effective_permissions: ["system_settings.read", "mcp_client.trust"],
};

function renderPage(user: User | null = mockUser) {
  const authValue: AuthContextValue = {
    user,
    status: "authenticated",
    login: vi.fn(),
    completeLogin: vi.fn(),
    applySession: vi.fn(),
    logout: vi.fn(),
  };

  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <AuthContext.Provider value={authValue}>
        <MemoryRouter initialEntries={["/admin/ai-connect"]}>
          <AiConnectSetupPage />
        </MemoryRouter>
      </AuthContext.Provider>
    </QueryClientProvider>,
  );
}

function mockCertifiedClients(data: CertifiedMcpClient[]) {
  return vi.spyOn(mcpClientsApi, "fetchCertifiedMcpClients").mockResolvedValue({ data });
}

async function openWizard(user: ReturnType<typeof userEvent.setup>, service: "Claude" | "ChatGPT" | "Muse") {
  await user.click(screen.getByRole("radio", { name: service }));
  await user.click(screen.getByRole("button", { name: "次へ" }));
  return screen.getByRole("dialog");
}

function stepItems(dialog: HTMLElement) {
  return within(within(dialog).getByRole("list", { name: "手順" })).getAllByRole("listitem");
}

beforeEach(() => {
  vi.mocked(notify.success).mockClear();
  mockCertifiedClients([]);
});

afterEach(() => {
  vi.restoreAllMocks();
});

describe("AiConnectSetupPage", () => {
  it("shows a permission denied state without system_settings.read", () => {
    renderPage({ ...mockUser, effective_features: [], effective_permissions: [] });

    expect(
      screen.getByText("AI連携の設定を確認する権限がありません。必要な場合は管理者に付与を依頼してください。"),
    ).toBeInTheDocument();
    expect(screen.queryByRole("radio")).not.toBeInTheDocument();
    expect(screen.queryByText(getMcpEndpointUrl())).not.toBeInTheDocument();
  });

  it("shows the page with system_settings.read alone, hides the certified apps section and does not load the list", () => {
    const spy = vi.spyOn(mcpClientsApi, "fetchCertifiedMcpClients");
    renderPage({ ...mockUser, effective_permissions: ["system_settings.read"] });

    expect(screen.getByRole("group", { name: "接続用URL" })).toBeInTheDocument();
    expect(screen.getByText(getMcpEndpointUrl())).toBeInTheDocument();
    expect(screen.queryByText("認定アプリ")).not.toBeInTheDocument();
    expect(screen.queryByRole("table")).not.toBeInTheDocument();
    expect(spy).not.toHaveBeenCalled();
  });

  it("shows the empty state of the certified apps section", async () => {
    renderPage();

    expect(await screen.findByText("認定済みのアプリはありません")).toBeInTheDocument();
    expect(screen.getByText("既存の連携は残ります。『API・MCP連携』で停止してください。")).toBeInTheDocument();
  });

  it("lists certified apps with name, host, certifier and date", async () => {
    mockCertifiedClients([certifiedClient]);
    renderPage();

    const table = await screen.findByRole("table");
    const row = within(table).getByText("Muse").closest("tr");
    expect(row).not.toBeNull();
    expect(within(row as HTMLElement).getByText("muse.example.com")).toBeInTheDocument();
    expect(within(row as HTMLElement).getByText("山田 太郎")).toBeInTheDocument();
    expect(screen.queryByText("認定済みのアプリはありません")).not.toBeInTheDocument();
  });

  it("shows an error when the certified apps cannot be loaded", async () => {
    vi.spyOn(mcpClientsApi, "fetchCertifiedMcpClients").mockRejectedValue(new ApiError(500, "サーバーエラーです。"));
    renderPage();

    expect(await screen.findByText("サーバーエラーです。")).toBeInTheDocument();
  });

  it("uncertifies after confirmation and shows a success toast", async () => {
    const user = userEvent.setup();
    mockCertifiedClients([certifiedClient]);
    const uncertifySpy = vi.spyOn(mcpClientsApi, "uncertifyMcpClient").mockResolvedValue(undefined);
    renderPage();

    await user.click(await screen.findByRole("button", { name: "認定を解除" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText("既存の連携は残ります。『API・MCP連携』で停止してください。", { exact: false })).toBeInTheDocument();
    expect(uncertifySpy).not.toHaveBeenCalled();

    await user.click(within(dialog).getByRole("button", { name: "認定を解除する" }));

    await vi.waitFor(() => {
      expect(uncertifySpy).toHaveBeenCalledWith("client-muse");
    });
    expect(notify.success).toHaveBeenCalledWith("認定を解除しました", expect.anything());
  });

  it("keeps the dialog open and shows the error when uncertify fails", async () => {
    const user = userEvent.setup();
    mockCertifiedClients([certifiedClient]);
    vi.spyOn(mcpClientsApi, "uncertifyMcpClient").mockRejectedValue(new ApiError(403, "権限がありません。"));
    renderPage();

    await user.click(await screen.findByRole("button", { name: "認定を解除" }));
    await user.click(within(screen.getByRole("dialog")).getByRole("button", { name: "認定を解除する" }));

    expect(await screen.findByText("権限がありません。")).toBeInTheDocument();
    expect(screen.getByRole("dialog")).toBeInTheDocument();
    expect(notify.success).not.toHaveBeenCalled();
  });

  it("shows the connection URL with a copy button for an admin", () => {
    renderPage();

    expect(screen.getByRole("heading", { name: "AI連携の設定" })).toBeInTheDocument();
    expect(screen.getByText(getMcpEndpointUrl())).toBeInTheDocument();
    expect(screen.getByRole("group", { name: "接続用URL" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "コピー" })).toBeInTheDocument();
  });

  it("copies the connection URL and confirms it", async () => {
    const user = userEvent.setup();
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, "clipboard", { value: { writeText }, configurable: true });
    renderPage();

    await user.click(screen.getByRole("button", { name: "コピー" }));

    expect(writeText).toHaveBeenCalledWith(getMcpEndpointUrl());
    expect(await screen.findByText("コピーしました")).toBeInTheDocument();
  });

  it("disables 次へ until a service is chosen", async () => {
    const user = userEvent.setup();
    renderPage();

    expect(screen.getByRole("button", { name: "次へ" })).toBeDisabled();
    await user.click(screen.getByRole("radio", { name: "Claude" }));
    expect(screen.getByRole("button", { name: "次へ" })).toBeEnabled();
  });

  it("opens a 3-step wizard for Claude with the guide notice first and the URL in the connector step", async () => {
    const user = userEvent.setup();
    renderPage();

    const dialog = await openWizard(user, "Claude");

    expect(within(dialog).getByText(GUIDE_NOTICE)).toBeInTheDocument();
    expect(stepItems(dialog)).toHaveLength(3);
    expect(within(dialog).getByText("ステップ 1/3: Claudeにコネクターを追加する")).toBeInTheDocument();
    expect(within(dialog).queryByText("ステップ 1/3: 接続用URLをコピー")).not.toBeInTheDocument();
    expect(within(dialog).getByRole("group", { name: "接続用URL" })).toHaveTextContent(getMcpEndpointUrl());
  });

  it("opens a 3-step wizard for ChatGPT with the URL in the MCP server step", async () => {
    const user = userEvent.setup();
    renderPage();

    const dialog = await openWizard(user, "ChatGPT");

    expect(within(dialog).getByText(GUIDE_NOTICE)).toBeInTheDocument();
    expect(stepItems(dialog)).toHaveLength(3);
    expect(within(dialog).getByText("ステップ 1/3: ChatGPTにMCPサーバーを追加する")).toBeInTheDocument();
    expect(within(dialog).getByRole("group", { name: "接続用URL" })).toHaveTextContent(getMcpEndpointUrl());
  });

  it("opens a 3-step wizard for Muse", async () => {
    const user = userEvent.setup();
    renderPage();

    const dialog = await openWizard(user, "Muse");

    expect(within(dialog).getByText(GUIDE_NOTICE)).toBeInTheDocument();
    expect(stepItems(dialog)).toHaveLength(3);
  });
});
