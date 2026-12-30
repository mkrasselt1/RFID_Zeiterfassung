<?php

use App\Http\Middleware\AuthenticateMcp;
use App\Mcp\Servers\Zeiterfassung;
use Laravel\Mcp\Facades\Mcp;

/*
 * MCP-Schnittstelle: Lesezugriff auf die Zeiterfassung für KI-Assistenten.
 *
 * Erreichbar unter <server>/mcp/zeiterfassung, abgesichert über ein Token aus
 * den Einstellungen. Ohne gesetztes Token antwortet die Route mit 503 — eine
 * Schnittstelle auf Personaldaten darf nicht dadurch offen sein, dass es sie
 * gibt.
 */
Mcp::web('mcp/zeiterfassung', Zeiterfassung::class)
    ->middleware(AuthenticateMcp::class)
    ->name('mcp.zeiterfassung');
