<?php

namespace App\Services\CalendarSync;

use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Ein Google-Termin, so wie der Abgleich ihn braucht — und nicht mehr.
 *
 * Bewusst ein eigener Wert statt des rohen API-Arrays: die Vergleichslogik soll
 * ohne Netz und ohne Googles Datenformat prüfbar sein. Wer einen Termin von
 * Hand baut (im Test), baut dasselbe wie die Anbindung.
 *
 * Zeiten liegen immer in der Zeitzone des Betriebs vor. Stempelungen stehen als
 * Ortszeit in der Datenbank, Google antwortet mit Zeitzonen-Versatz — ohne diese
 * Umrechnung verglichen man 07:00 mit 06:00Z und fände überall Abweichungen.
 */
readonly class CalendarEvent
{
    public function __construct(
        public string $calendarId,
        public string $eventId,
        public string $summary,
        public CarbonImmutable $start,
        public ?CarbonImmutable $end,
        /** Abgesagt (`status = cancelled`) — der Termin existiert nur noch als Grabstein. */
        public bool $cancelled = false,
        /** Ganztägig: hat kein Uhrzeit-Paar und taugt nicht zum Zeitvergleich. */
        public bool $allDay = false,
        public ?CarbonImmutable $updatedAt = null,
    ) {
    }

    /**
     * Aus Googles Antwort.
     *
     * `null`, wo sich kein Zeitpunkt lesen lässt: ein abgesagter Termin trägt
     * mitunter nur noch `id` und `status`. Verlorengeht dadurch nichts — zu
     * einem Verweis ohne Termin im Zeitfenster fragt der Abgleich ohnehin
     * gezielt nach (`GoogleCalendarApi::GetCalendarEvent`), und erst die
     * Antwort darauf entscheidet zwischen gelöscht und verschoben.
     */
    public static function fromApi(string $calendarId, array $item, DateTimeZone|string $timezone): ?self
    {
        $eventId = $item['id'] ?? null;
        if (! is_string($eventId) || $eventId === '') {
            return null;
        }

        $cancelled = ($item['status'] ?? '') === 'cancelled';
        $allDay = isset($item['start']['date']) && ! isset($item['start']['dateTime']);

        $start = self::parse($item['start'] ?? null, $timezone);
        $end = self::parse($item['end'] ?? null, $timezone);

        if ($start === null) {
            return null;
        }

        return new self(
            calendarId: $calendarId,
            eventId: $eventId,
            summary: (string) ($item['summary'] ?? ''),
            start: $start,
            end: $end,
            cancelled: $cancelled,
            allDay: $allDay,
            updatedAt: isset($item['updated'])
                ? CarbonImmutable::parse($item['updated'])->setTimezone($timezone)
                : null,
        );
    }

    private static function parse(?array $slot, DateTimeZone|string $timezone): ?CarbonImmutable
    {
        if ($slot === null) {
            return null;
        }
        $raw = $slot['dateTime'] ?? $slot['date'] ?? null;

        return is_string($raw) && $raw !== ''
            ? CarbonImmutable::parse($raw)->setTimezone($timezone)
            : null;
    }

    /**
     * Sieht dieser Termin nach einem von uns angelegten Arbeitszeit-Termin aus?
     *
     * Entscheidet mit darüber, was angeboten werden darf: einen Termin, den die
     * Zeiterfassung selbst geschrieben hat, darf man zum Löschen anbieten. Einen
     * fremden Termin — eine Besprechung, ein Zahnarzttermin — niemals, auch wenn
     * er zufällig in der Arbeitszeit liegt.
     *
     * Erkannt wird am Betreff, den `CreateCalendarEvent` schreibt. Das ist ein
     * Indiz, kein Beweis: wer seinen eigenen Termin „Arbeitszeit" nennt, wird
     * mitgezählt. Deshalb bleibt das Löschen auch hier eine Einzelentscheidung
     * des Menschen und passiert nie von selbst.
     */
    public function looksLikeWorktimeEvent(): bool
    {
        return str_contains(mb_strtolower($this->summary), 'arbeitszeit');
    }
}
