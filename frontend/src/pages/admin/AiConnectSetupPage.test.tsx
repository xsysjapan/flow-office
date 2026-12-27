import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import * as mcpClientsApi from "../../api/mcpClients";
import * as mcpDestinationsApi from "../../api/mcpDestinations";
import { ApiError } from "../../api/client";
import type { CertifiedMcpClient, McpDestination, User } from "../../api/types";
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

const muse: McpDestination = {
  destination_id: "dest-muse",
  redirect_uri: "https://agent.meta.ai/api/hatch/oauth/callback",
  label: "Muse",
  refresh_token_policy: "reuse",
  trusted_by_user_id: "user-1",
  trusted_by_user_name: "山田 太郎",
  trusted_at: "2026-12-20T09:30:00+09:00",
};

const rotating: McpDestination = {
  ...muse,
  destination_id: "dest-claude",
  redirect_uri: "https://claude.ai/api/mcp/auth_callback",
  label: "Claude",
  refresh_token_policy: "rotate",
};

function mockDestinations(data: McpDestination[]) {
  return vi.spyOn(mcpDestinationsApi, "fetchMcpDestinations").mockResolvedValue({ data });
}

async function destinationRow(name: string) {
  const table = await screen.findByRole("table");
  const row = within(table).getAllByRole("row").find((element) => element.textContent?.includes(name));
  expect(row).toBeDefined();
  return within(row as HTMLElement);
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
  mockDestinations([]);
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
    const destinationsSpy = vi.spyOn(mcpDestinationsApi, "fetchMcpDestinations");
    renderPage({ ...mockUser, effective_permissions: ["system_settings.read"] });

    expect(screen.getByRole("group", { name: "接続用URL" })).toBeInTheDocument();
    expect(screen.getByText(getMcpEndpointUrl())).toBeInTheDocument();
    expect(screen.queryByText("個別に認定したアプリ(従来)")).not.toBeInTheDocument();
    expect(screen.queryByText("認定した接続先")).not.toBeInTheDocument();
    expect(screen.queryByRole("table")).not.toBeInTheDocument();
    expect(spy).not.toHaveBeenCalled();
    expect(destinationsSpy).not.toHaveBeenCalled();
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
  describe("認定した接続先", () => {
    it("shows the empty state with the trust button when no destination is trusted", async () => {
      renderPage();

      expect(await screen.findByText("認定した接続先はまだありません。")).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "接続先を認定する" })).toBeInTheDocument();
      expect(screen.getByText("個別に認定したアプリ(従来)")).toBeInTheDocument();
    });

    it("lists destinations with the URL as the main value, the name, the certifier and the policy badge", async () => {
      mockDestinations([muse, rotating]);
      renderPage();

      const table = await screen.findByRole("table");
      expect(within(table).getAllByRole("columnheader").map((header) => header.textContent)).toEqual([
        "接続先",
        "名前・認定",
        "更新の扱い",
        "操作",
      ]);
      const museRow = await destinationRow("Muse");
      expect(museRow.getByText(muse.redirect_uri)).toBeInTheDocument();
      expect(museRow.getByText(/山田 太郎・/)).toBeInTheDocument();
      expect(museRow.getByText("入れ替えなし")).toBeInTheDocument();
      const claudeRow = await destinationRow("Claude");
      expect(claudeRow.getByText("入れ替える")).toBeInTheDocument();
    });

    it("validates the URL on blur and blocks the submit without a name", async () => {
      const user = userEvent.setup();
      mockDestinations([]);
      const trustSpy = vi.spyOn(mcpDestinationsApi, "trustMcpDestination");
      renderPage();

      await user.click(await screen.findByRole("button", { name: "接続先を認定する" }));
      const dialog = screen.getByRole("dialog");
      await user.type(within(dialog).getByLabelText(/接続先のURL/), "http://example.com/cb?x=1");
      await user.tab();
      expect(within(dialog).getByText(/\?\(クエリ\)と/)).toBeInTheDocument();

      await user.click(within(dialog).getByRole("button", { name: "認定する" }));
      expect(within(dialog).getByText("名前を入力してください。")).toBeInTheDocument();
      expect(trustSpy).not.toHaveBeenCalled();
    });

    it("trusts the trimmed URL and name with the rotate policy by default and shows a toast", async () => {
      const user = userEvent.setup();
      mockDestinations([]);
      const trustSpy = vi.spyOn(mcpDestinationsApi, "trustMcpDestination").mockResolvedValue({ data: muse });
      renderPage();

      await user.click(await screen.findByRole("button", { name: "接続先を認定する" }));
      const dialog = screen.getByRole("dialog");
      await user.type(within(dialog).getByLabelText(/接続先のURL/), "  https://agent.meta.ai/api/hatch/oauth/callback  ");
      await user.type(within(dialog).getByLabelText(/名前\(メモ\)/), " Muse ");
      await user.click(within(dialog).getByRole("button", { name: "認定する" }));

      await vi.waitFor(() => {
        expect(trustSpy).toHaveBeenCalledWith({
          redirect_uri: "https://agent.meta.ai/api/hatch/oauth/callback",
          label: "Muse",
          refresh_token_policy: "rotate",
        });
      });
      expect(notify.success).toHaveBeenCalledWith("接続先を認定しました", expect.anything());
    });

    it("shows the reuse warning in the dialog and sends the reuse policy when the checkbox is on", async () => {
      const user = userEvent.setup();
      mockDestinations([]);
      const trustSpy = vi.spyOn(mcpDestinationsApi, "trustMcpDestination").mockResolvedValue({ data: muse });
      renderPage();

      await user.click(await screen.findByRole("button", { name: "接続先を認定する" }));
      const dialog = screen.getByRole("dialog");
      expect(within(dialog).queryByText(/この接続先から接続する全てのアプリに適用されます/)).not.toBeInTheDocument();
      await user.click(within(dialog).getByRole("checkbox", { name: "更新用の鍵を入れ替えない" }));
      expect(within(dialog).getByText(/この接続先から接続する全てのアプリに適用されます/)).toBeInTheDocument();

      await user.type(within(dialog).getByLabelText(/接続先のURL/), "https://agent.meta.ai/api/hatch/oauth/callback");
      await user.type(within(dialog).getByLabelText(/名前\(メモ\)/), "Muse");
      await user.click(within(dialog).getByRole("button", { name: "認定する" }));

      await vi.waitFor(() => {
        expect(trustSpy).toHaveBeenCalledWith(expect.objectContaining({ refresh_token_policy: "reuse" }));
      });
    });

    it("shows the 422 URL message under the URL field and keeps the dialog open", async () => {
      const user = userEvent.setup();
      mockDestinations([]);
      vi.spyOn(mcpDestinationsApi, "trustMcpDestination").mockRejectedValue(
        new ApiError(422, "The redirect uri is invalid.", { redirect_uri: ["このURLは認定できません。"] }),
      );
      renderPage();

      await user.click(await screen.findByRole("button", { name: "接続先を認定する" }));
      const dialog = screen.getByRole("dialog");
      await user.type(within(dialog).getByLabelText(/接続先のURL/), "https://example.com/cb");
      await user.type(within(dialog).getByLabelText(/名前\(メモ\)/), "Example");
      await user.click(within(dialog).getByRole("button", { name: "認定する" }));

      expect(await within(dialog).findByText("このURLは認定できません。")).toBeInTheDocument();
      expect(screen.getByRole("dialog")).toBeInTheDocument();
      expect(notify.success).not.toHaveBeenCalled();
    });

    it("changes the refresh policy from the row menu, with the warning when 入れ替えなし is picked", async () => {
      const user = userEvent.setup();
      mockDestinations([rotating]);
      const changeSpy = vi
        .spyOn(mcpDestinationsApi, "changeMcpDestinationRefreshPolicy")
        .mockResolvedValue({ data: { ...rotating, refresh_token_policy: "reuse" } });
      renderPage();

      const row = await destinationRow("Claude");
      await user.click(row.getByRole("button", { name: "Claudeの操作" }));
      await user.click(await screen.findByRole("menuitem", { name: "更新の扱いを変える" }));

      const dialog = screen.getByRole("dialog");
      expect(within(dialog).queryByText(/この接続先から接続する全てのアプリに適用されます/)).not.toBeInTheDocument();
      await user.click(within(dialog).getByRole("radio", { name: "入れ替えなし" }));
      expect(within(dialog).getByText(/この接続先から接続する全てのアプリに適用されます/)).toBeInTheDocument();
      await user.click(within(dialog).getByRole("button", { name: "変更する" }));

      await vi.waitFor(() => {
        expect(changeSpy).toHaveBeenCalledWith("dest-claude", "reuse");
      });
      expect(notify.success).toHaveBeenCalledWith("更新の扱いを変えました", expect.anything());
    });

    it("untrusts a destination after confirmation and keeps the dialog open on failure", async () => {
      const user = userEvent.setup();
      mockDestinations([muse]);
      const untrustSpy = vi
        .spyOn(mcpDestinationsApi, "untrustMcpDestination")
        .mockRejectedValue(new ApiError(403, "権限がありません。"));
      renderPage();

      const row = await destinationRow("Muse");
      await user.click(row.getByRole("button", { name: "Museの操作" }));
      await user.click(await screen.findByRole("menuitem", { name: "認定を解除" }));

      const dialog = screen.getByRole("dialog");
      expect(within(dialog).getByText(/次に同じ接続先から接続するときは、あらためて認定が必要になります。/)).toBeInTheDocument();
      expect(untrustSpy).not.toHaveBeenCalled();

      await user.click(within(dialog).getByRole("button", { name: "認定を解除する" }));

      expect(await screen.findByText("権限がありません。")).toBeInTheDocument();
      expect(screen.getByRole("dialog")).toBeInTheDocument();
      expect(untrustSpy).toHaveBeenCalledWith("dest-muse");
      expect(notify.success).not.toHaveBeenCalled();
    });
  });
});
