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

const ADMIN_CONFIRM_STEP: GuideStep = {
  title: '会社でコネクターが登録済みか確認',
  body: [
    'あなたの会社で管理者がflow-officeのコネクターを登録済みか確認します。',
    '未登録の場合は、管理者に「AI連携の設定」での登録を依頼してください。',
  ],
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
        ADMIN_CONFIRM_STEP,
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
        ADMIN_CONFIRM_STEP,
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
          title: '接続用URLをコピー',
          body: ['Museにflow-officeを登録するときに使う接続用URLです。'],
          copyValues: [{ label: '接続用URL', value: mcpUrl }],
        },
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
            'クライアントIDは通常不要です。接続画面でクライアントIDを求められた場合は、管理者に依頼してください(管理者は「管理者向け」の手順の注記で発行します)。',
          ],
        },
      ]
  }
}

/** 管理者向けの手順(組織へのコネクター登録。Museは社員が各自登録するため管理者の登録は無い)。 */
export function getAdminGuide(service: ServiceKey, { mcpUrl }: GuideOptions): GuideStep[] {
  switch (service) {
    case 'claude':
      return [
        {
          title: '接続用URLをコピー',
          body: ['Claudeのコネクター登録に使う接続用URLです。'],
          copyValues: [{ label: '接続用URL', value: mcpUrl }],
        },
        {
          title: 'Claudeにコネクターを追加する',
          body: [
            'Organization settings → Connectors → Add → Custom → Web の順に進みます。',
            'URLに接続用URL、名称に flow-office を設定します。Sign-in methodはOAuthを選びます。',
          ],
        },
        {
          title: 'OAuthクライアントを設定する',
          body: [
            'Your own OAuth clientに、運用担当者が「php artisan mcp:register-client」で発行したClient IDを入力します(値はこの画面に表示しません)。',
            '次のredirect URIを、運用担当者に事前登録クライアントへ登録してもらいます。',
          ],
          copyValues: [{ label: 'redirect URI', value: CLAUDE_REDIRECT_URI }],
        },
        {
          title: '登録の完了',
          body: ['登録が済んだら、社員は「API・MCP連携」画面からClaudeに接続できます。'],
        },
      ]
    case 'chatgpt':
      return [
        {
          title: '接続用URLをコピー',
          body: ['ChatGPTのカスタムMCPサーバー登録に使う接続用URLです。'],
          copyValues: [{ label: '接続用URL', value: mcpUrl }],
        },
        {
          title: 'ChatGPTにMCPサーバーを追加する',
          body: [
            'Plugins → Add custom MCP server の順に進みます。',
            '名称に flow-office、MCP URLに接続用URL、認証はOAuthを設定します。',
          ],
        },
        {
          title: 'OAuthコールバックURIを登録する',
          body: [
            '画面に表示されるOAuthコールバックURIを、運用担当者に伝えます。',
            '運用担当者が事前登録クライアントのredirect URIに追加します。',
          ],
        },
        {
          title: 'テスト接続して公開する',
          body: [
            'テスト接続でツールが表示されることを確認し、ワークスペース内に公開します。',
            'ツールの定義を変えたときは、再スキャン・承認・再公開が必要です。',
          ],
        },
      ]
    case 'muse':
      return [
        {
          title: '組織への登録は不要',
          body: [
            'Museは管理者が組織に登録する必要はありません。社員が各自で「API・MCP連携」画面から登録します。',
            'クライアントIDも不要です(DCRで社員が各自登録します)。',
          ],
        },
        {
          title: '社員への案内',
          body: ['社員は「API・MCP連携」画面の「Muse」を選ぶと、登録手順を確認できます。'],
        },
        {
          title: 'つながらない場合の注記',
          body: [
            'Museの接続画面でクライアントIDを求められた場合だけ、運用担当者が事前登録クライアントを発行します。',
            '運用担当者は次のコマンドを実行し、表示されたクライアントIDを社員に伝えます。redirect URIは下の値をそのまま使います。',
            'php artisan mcp:register-client "Muse" "<下のredirect URI>"',
          ],
          copyValues: [{ label: 'Museのredirect URI', value: MUSE_REDIRECT_URI }],
        },
      ]
  }
}
