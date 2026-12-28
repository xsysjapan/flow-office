// AI連携の手順の文言。正は docs/25-usecases-integrations-mcp.md「接続手順」(224行目付近)。
// 文言を変えるときは先にdocs/25を直し、ここはそこから転記する(二重管理しない)。
// 画面名・ボタン名は各社の更新で異なる場合があるため、画面には GUIDE_NOTICE を必ず出す。

export type GuideStep = {
  title: string
  /** 段落の配列。プレーンテキスト。 */
  body: string[]
  /** 画面でコピーボタン付きで出す値(接続用URL・redirect URI・依頼文など)。 */
  copyValues?: { label: string; value: string }[]
}

export type ServiceKey = 'claude' | 'chatgpt' | 'muse'

export const GUIDE_NOTICE = '画面名・ボタン名は各社の更新で異なる場合があります(実機未確認)'

export const CLAUDE_REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback'

export const MUSE_REDIRECT_URI = 'https://agent.meta.ai/api/hatch/oauth/callback'

type GuideOptions = { mcpUrl: string }

function adminConfirmStep(mcpUrl: string): GuideStep {
  return {
    title: '会社でコネクターが登録済みか確認',
    body: [
      'あなたの会社で管理者がflow-officeのコネクターを登録済みか確認します。',
      'まだの場合は、管理者に、flow-officeのコネクターの登録を依頼してください(管理者は、接続用URLをコネクターのMCP URLに入力するだけで登録できます)。',
    ],
    copyValues: [{ label: '接続用URL(管理者がコネクターを登録するときに入力します)', value: mcpUrl }],
  }
}

/** 社員向けの手順(管理者が組織に登録済みのサービスは管理者登録の確認から始める)。 */
export function getEmployeeGuide(service: ServiceKey, { mcpUrl }: GuideOptions): GuideStep[] {
  const finishStep: GuideStep = {
    title: '許可して完了',
    body: [
      'flow-officeの許可画面で内容を確認し「許可する」を押します。',
      '完了後は「API・MCP連携」画面の「連携中のアプリ」に表示されます。',
    ],
  }

  switch (service) {
    case 'claude':
      return [
        adminConfirmStep(mcpUrl),
        {
          title: 'Claudeで接続する',
          body: [
            'Claudeのコネクターから flow-office を選び「Connect」を押します。',
            '会社アカウントでSSOログインします。',
          ],
        },
        {
          ...finishStep,
          body: [...finishStep.body, '最後に会話でコネクターを有効にしてください。'],
        },
      ]
    case 'chatgpt':
      return [
        adminConfirmStep(mcpUrl),
        {
          title: 'ChatGPTで接続する',
          body: ['ChatGPTで flow-office を接続し、会社アカウントでログインします。'],
        },
        {
          ...finishStep,
          body: [...finishStep.body, '利用するときは会話で `@flow-office` と入力します。'],
        },
      ]
    case 'muse':
      return [
        {
          title: 'Museに依頼する',
          body: ['Museに次の依頼文を送ると、Custom Connectorの登録を進められます。'],
          copyValues: [
            {
              label: 'Museに送る依頼文',
              value: `flow-officeのCustom Connectorを作成してください。Remote MCP endpoint: ${mcpUrl}、Transport: Streamable HTTP、Authentication: OAuth 2.1 Authorization Code + PKCE。会社アカウントの認証画面を開いてください。認証情報をチャットに入力・保持しないでください`,
            },
          ],
        },
        {
          ...finishStep,
          body: [
            ...finishStep.body,
            'クライアントIDの入力は不要です。',
          ],
        },
      ]
  }
}
