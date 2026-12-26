<?php

use App\Http\Middleware\AuthenticateMcpToken;
use App\Integrations\Mcp\OpsServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/ops', OpsServer::class)->middleware([AuthenticateMcpToken::class, 'throttle:mcp-server'])->name('mcp.server');
