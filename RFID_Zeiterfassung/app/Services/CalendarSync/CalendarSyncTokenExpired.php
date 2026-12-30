<?php

namespace App\Services\CalendarSync;

use Exception;

/**
 * Googles Antwort 410 auf ein zu altes Sync-Token.
 *
 * Kein Fehler im eigentlichen Sinn, sondern die Aufforderung, den Zeitraum
 * wieder vollständig zu lesen statt nur die Änderungen seit dem letzten Lauf.
 * Eigene Klasse, damit ein Aufrufer genau darauf reagieren kann, ohne jede
 * andere API-Störung mit zu verschlucken.
 */
class CalendarSyncTokenExpired extends Exception
{
}
