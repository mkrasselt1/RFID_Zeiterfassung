<?php

namespace App\Services\CalendarSync;

use Carbon\CarbonInterface;

/**
 * Woher die Termine der rechten Seite kommen.
 *
 * Eine Schnittstelle, damit die Vergleichslogik und die Seite ohne Google
 * prüfbar bleiben: im Betrieb steht hier `GoogleCalendarEventSource`, im Test
 * `ArrayCalendarEventSource` mit von Hand gebauten Terminen. Ohne diesen Schnitt
 * wäre die ganze Funktion nur gegen die echte API zu testen — also praktisch gar
 * nicht.
 */
interface CalendarEventSource
{
    /**
     * Termine eines Kalenders im Zeitraum.
     *
     * @return CalendarEvent[]
     */
    public function eventsBetween(string $calendarId, CarbonInterface $from, CarbonInterface $to): array;

    /**
     * Zeigt ein Verweis ins Leere, weil der Termin gelöscht wurde?
     *
     * `true` = nachweislich gelöscht, `false` = gibt es noch (also anderswo),
     * `null` = nicht geklärt. Das Offenlassen ist wichtig: ein verschobener
     * Termin darf nicht als gelöscht gemeldet werden.
     */
    public function eventWasDeleted(string $calendarId, string $eventId): ?bool;
}
