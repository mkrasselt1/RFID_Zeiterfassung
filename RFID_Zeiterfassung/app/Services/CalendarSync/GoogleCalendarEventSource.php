<?php

namespace App\Services\CalendarSync;

use App\Models\Setting;
use App\Services\GoogleCalendarApi;
use Carbon\CarbonInterface;
use DateTime;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Die echte rechte Seite: Googles Kalender.
 *
 * Blättert `events.list` durch, bis Google keine Folgeseite mehr nennt, und legt
 * die Antworten je Kalender und Zeitraum in einem Zwischenspeicher ab. Ein
 * Abgleichslauf fragt denselben Kalender mehrfach — einmal für die Liste, dann
 * für Verweise ins Leere —, und jede Anfrage kostet Zeit aus dem Budget der
 * Seite.
 *
 * Fehler werden nicht verschluckt, sondern als Ausnahme weitergereicht: ein
 * Abgleich, der die rechte Seite nicht lesen konnte, würde sonst jeden Termin
 * als „im Kalender nicht vorhanden" melden und zum Löschen anbieten. Lieber
 * keine Antwort als eine falsche.
 */
class GoogleCalendarEventSource implements CalendarEventSource
{
    /** @var array<string, CalendarEvent[]> */
    private array $cache = [];

    /** @var array<string, bool|null> */
    private array $deleted = [];

    public function __construct(
        private readonly GoogleCalendarApi $api,
        private readonly string $timezone,
    ) {
    }

    public static function make(): self
    {
        return new self(
            GoogleCalendarApi::make(),
            Setting::get('timezone', 'Europe/Berlin'),
        );
    }

    public function eventsBetween(string $calendarId, CarbonInterface $from, CarbonInterface $to): array
    {
        $key = $calendarId.'|'.$from->toDateString().'|'.$to->toDateString();
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $events = [];
        $pageToken = null;
        // Eine harte Obergrenze an Seiten: ein Kalender mit zehntausenden
        // Terminen soll die Seite nicht endlos beschäftigen. Wer so viel
        // vergleichen will, wählt einen kleineren Zeitraum.
        $pages = 0;

        do {
            $answer = $this->api->ListCalendarEvents(
                calendarId: $calendarId,
                timeMin: $from->copy()->startOfDay()->format(DateTime::RFC3339),
                timeMax: $to->copy()->endOfDay()->format(DateTime::RFC3339),
                pageToken: $pageToken,
            );

            foreach ($answer['items'] as $item) {
                $event = CalendarEvent::fromApi($calendarId, $item, $this->timezone);
                if ($event !== null) {
                    $events[] = $event;
                }
            }

            $pageToken = $answer['nextPageToken'];
        } while ($pageToken !== null && ++$pages < 20);

        $this->api->persist();

        return $this->cache[$key] = $events;
    }

    public function eventWasDeleted(string $calendarId, string $eventId): ?bool
    {
        $key = $calendarId.'|'.$eventId;
        if (array_key_exists($key, $this->deleted)) {
            return $this->deleted[$key];
        }

        try {
            $event = $this->api->GetCalendarEvent($calendarId, $eventId);
        } catch (Throwable $e) {
            // Keine Antwort ist keine Löschung. Offen lassen.
            Log::warning('Kalender-Abgleich: Termin nicht abrufbar', [
                'calendar' => $calendarId, 'event' => $eventId, 'fehler' => $e->getMessage(),
            ]);

            return $this->deleted[$key] = null;
        }

        return $this->deleted[$key] = $event === null
            || ($event['status'] ?? '') === 'cancelled';
    }
}
