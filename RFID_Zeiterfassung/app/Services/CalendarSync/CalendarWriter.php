<?php

namespace App\Services\CalendarSync;

use Carbon\CarbonInterface;

/**
 * Die schreibende Gegenseite des Abgleichs.
 *
 * Getrennt von `CalendarEventSource`, weil Lesen und Schreiben verschieden
 * gefährlich sind: ein Lesefehler kostet einen Abgleichslauf, ein Schreibfehler
 * verändert fremde Kalender. Getrennt von `GoogleCalendarApi`, weil die
 * Übernahme beider Richtungen prüfbar sein muss, ohne je etwas in einen echten
 * Kalender zu schreiben.
 */
interface CalendarWriter
{
    /** Legt einen Arbeitszeit-Termin an und gibt dessen ID zurück. */
    public function create(string $calendarId, string $summary, CarbonInterface $start, CarbonInterface $end): ?string;

    public function update(string $calendarId, string $eventId, string $summary, CarbonInterface $start, CarbonInterface $end): void;

    public function delete(string $calendarId, string $eventId): void;
}
