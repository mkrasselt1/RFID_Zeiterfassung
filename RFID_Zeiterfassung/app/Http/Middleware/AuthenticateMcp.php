<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zugangsschutz für den MCP-Server.
 *
 * Hinter dieser Schnittstelle liegen Personaldaten — Arbeitszeiten, Urlaub,
 * Abwesenheitsgründe. Sie darf nicht offen im Netz stehen, nur weil eine Route
 * existiert.
 *
 * Der Zugang hängt an einem Token, das unter *Einstellungen → Allgemein*
 * erzeugt wird. Ohne gesetztes Token ist die Schnittstelle **zu**, nicht offen:
 * ein Betrieb, der aktualisiert und von MCP nichts weiß, soll seine Daten nicht
 * dadurch preisgeben, dass diese Software ein Feature bekommen hat.
 *
 * Verglichen wird in konstanter Zeit, damit sich das Token nicht über die
 * Antwortdauer erraten lässt.
 */
class AuthenticateMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) Setting::get('mcp_token', '');

        if ($expected === '') {
            return response()->json([
                'error' => 'Die MCP-Schnittstelle ist nicht eingerichtet. '
                    .'Unter Einstellungen → Allgemein ein Token erzeugen.',
            ], 503);
        }

        $provided = (string) ($request->bearerToken() ?? '');

        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['error' => 'Kein gültiges Token.'], 401);
        }

        return $next($request);
    }
}
