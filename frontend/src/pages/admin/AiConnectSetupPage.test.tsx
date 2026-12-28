import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import type { User } from "../../api/types";
import { AuthContext, type AuthContextValue } from "../../auth/AuthContext";
import { GUIDE_NOTICE } from "../integrations/aiConnectGuides";
import { getMcpEndpointUrl } from "../../lib/mcpEndpoint";
import { AiConnectSetupPage } from "./AiConnectSetupPage";

const mockUser: User = {
  id: "user-1",
  name: "山田 太郎",
  email: "yamada@example.com",
  department: "情報システム部",
  job_title: "管理者",
  employment_status: "active",
  last_login_at: null,
  effective_features: ["administration.settings"],
  effective_permissions: ["system_settings.read", "mcp_client.manage"],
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

async function openWizard(user: ReturnType<typeof userEvent.setup>, service: "Claude" | "ChatGPT" | "Muse") {
  await user.click(screen.getByRole("radio", { name: service }));
  await user.click(screen.getByRole("button", { name: "次へ" }));
  return screen.getByRole("dialog");
}

function stepItems(dialog: HTMLElement) {
  return within(within(dialog).getByRole("list", { name: "手順" })).getAllByRole("listitem");
}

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

  it("has no certification or trust sections: only the connection URL, the steps and the link to the OAuth2 client screen", () => {
    renderPage();

    expect(screen.getByRole("group", { name: "接続用URL" })).toBeInTheDocument();
    expect(screen.queryByRole("table")).not.toBeInTheDocument();
    expect(screen.queryByText(/認定/)).not.toBeInTheDocument();
    expect(screen.queryByText(/接続先を/)).not.toBeInTheDocument();
    expect(screen.getByText(/信頼の管理は/)).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "OAuth2クライアント" })).toHaveAttribute("href", "/admin/oauth-clients");
  });

  it("shows the OAuth2 client screen name without a link when mcp_client.manage is missing", () => {
    renderPage({ ...mockUser, effective_permissions: ["system_settings.read"] });

    expect(screen.getByText(/信頼の管理は/)).toBeInTheDocument();
    expect(screen.queryByRole("link", { name: "OAuth2クライアント" })).not.toBeInTheDocument();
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
