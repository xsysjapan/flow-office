<?php

/*
 * OAuth2クライアントの管理(管理画面 → backend → mcp の内部管理API)の設定
 * (docs/changesets/20261224-admin-oauth-client-management 決定2・3・R9)。
 * 共有シークレットは`MCP_LINK_SHARED_SECRET`とは別の値にする。未設定なら管理画面は「MCPが設定されていません」を返す。
 */
return [
    // mcpのベースURL(例: https://example.com/mcp)。内部APIは{base}/internal/clients。
    'base_url' => env('MCP_ADMIN_BASE_URL'),

    // 内部管理APIの共有シークレット(`X-Mcp-Admin-Secret`ヘッダ)。mcp/と共通。
    'shared_secret' => env('MCP_ADMIN_SHARED_SECRET'),

    // 接続・全体のタイムアウト(秒)。
    'connect_timeout_seconds' => 3,
    'timeout_seconds' => 10,
];
