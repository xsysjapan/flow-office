<?php

/*
 * MCP連携(AIクライアント → mcp/ → フロントの承認ページ → backend)の設定
 * (docs/changesets/20261220-ai-connector-mcp/spec.md)。
 */
return [
    // 署名付き`request`(JWT HS256)の鍵。mcp/と共通。`MCP_LINK_SHARED_SECRET`とは別の値にする。
    'request_key' => env('MCP_LINK_REQUEST_KEY'),

    // コード交換API(`X-Mcp-Link-Secret`)の共有シークレット。mcp/と共通。HTTPS必須。
    'shared_secret' => env('MCP_LINK_SHARED_SECRET'),

    // `callback`として許可するmcp/の`/oauth/link/callback`の完全なURL(カンマ区切り。完全一致で照合する)。
    'callback_allowed' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_LINK_CALLBACK_ALLOWED', ''))))),

    'issuer' => 'flow-office-mcp',

    // ワンタイムコードの有効秒数。
    'code_ttl_seconds' => 120,
];
