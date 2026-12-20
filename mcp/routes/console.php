<?php

use Illuminate\Support\Facades\Schedule;

// 監査ログ(90日保持)と、トークン未発行のDCRクライアントの掃除。
Schedule::command('mcp:prune-audit-logs')->daily();
Schedule::command('mcp:prune-clients')->daily();
