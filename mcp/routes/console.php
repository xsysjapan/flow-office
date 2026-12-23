<?php

use Illuminate\Support\Facades\Schedule;

// 監査ログ(90日保持)と、トークン未発行のDCRクライアントの掃除。
Schedule::command('mcp:prune-audit-logs')->daily();
Schedule::command('mcp:prune-clients')->daily();
// backendへ送れなかった連携の失効通知の再送(上限12回。バックオフは IntegrationRevocationNotifier)。
Schedule::command('mcp:retry-revocation-notices')->everyFiveMinutes();
