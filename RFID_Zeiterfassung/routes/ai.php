<?php

use App\Mcp\Servers\Zeiterfassung;
use Laravel\Mcp\Facades\Mcp;

/*
 * MCP-Schnittstelle: Zugriff auf die Zeiterfassung für KI-Assistenten.
 *
 * Angemeldet wird sich über OAuth — der Assistent schickt die Person durch den
 * normalen Login des Panels und bekommt danach ein Zugriffstoken. Das ist
 * mehr als Bequemlichkeit: der Server weiß dadurch, *wer* fragt, und kann
 * Beschäftigten nur ihre eigenen Daten zeigen. Mit einem gemeinsamen Token sah
 * jeder, der es hatte, die Zeiten aller.
 *
 * `oauthRoutes()` veröffentlicht die Metadaten, die ein MCP-Client zum Anmelden
 * braucht (`/.well-known/oauth-*`), und nimmt die dynamische Registrierung von
 * Clients entgegen — ohne die müsste man jeden Assistenten von Hand eintragen.
 */
Mcp::oauthRoutes();

Mcp::web('mcp/zeiterfassung', Zeiterfassung::class)
    ->middleware('auth:api')
    ->name('mcp.zeiterfassung');
