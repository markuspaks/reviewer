<?php

use App\Http\Middleware\AuthenticateMcpToken;
use App\Mcp\Servers\ReviewerServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp', ReviewerServer::class)->middleware(AuthenticateMcpToken::class);
