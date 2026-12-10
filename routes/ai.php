<?php

use App\Http\Middleware\AuthenticateMcpToken;
use App\Integrations\Mcp\OpsServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/ops', OpsServer::class)->middleware([AuthenticateMcpToken::class, 'throttle:120,1'])->name('mcp.server');
