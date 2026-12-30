<?php

namespace App\Services\CalendarSync;

use Carbon\CarbonInterface;

/**
 * Eine rechte Seite aus der Hand — für Tests und für die Vorführung ohne
 * Google-Zugang.
 *
 * Hält fertige `CalendarEvent`-Werte und filtert sie nach Kalender und Zeitraum,
 * so wie Google es täte. Damit lässt sich der ganze Weg bis in die Filament-
 * Seite prüfen, ohne je eine Verbindung aufzubauen.
 */
class ArrayCalendarEventSource implements CalendarEventSource
{
    /**
     * @param  CalendarEvent[]  $events
     * @param  array<string,bool|null>  $deleted  Event-ID => gelöscht ja/nein/unbekannt
     */
    public function __construct(
        private array $events = [],
        private array $deleted = [],
    ) {
    }

    public function eventsBetween(string $calendarId, CarbonInterface $from, CarbonInterface $to): array
    {
        return array_values(array_filter($this->events, fn (CalendarEvent $e) => $e->calendarId === $calendarId
            && $e->start->greaterThanOrEqualTo($from->copy()->startOfDay())
            && $e->start->lessThanOrEqualTo($to->copy()->endOfDay())));
    }

    public function eventWasDeleted(string $calendarId, string $eventId): ?bool
    {
        return $this->deleted[$eventId] ?? null;
    }
}
