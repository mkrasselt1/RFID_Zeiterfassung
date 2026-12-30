<?php

namespace App\Services\CalendarSync;

use App\Models\Setting;
use App\Services\GoogleCalendarApi;
use Carbon\CarbonInterface;
use DateTime;

/**
 * Schreibt in den echten Google Kalender — mit denselben Aufrufen, die das
 * Ein- und Ausstempeln schon benutzt, damit ein nachgetragener Termin aussieht
 * wie ein normal entstandener.
 */
class GoogleCalendarWriter implements CalendarWriter
{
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

    public function create(string $calendarId, string $summary, CarbonInterface $start, CarbonInterface $end): ?string
    {
        $id = $this->api->CreateCalendarEvent(
            $calendarId,
            $summary,
            false,
            false,
            false,
            [
                'start_time' => $start->copy()->toDateTimeImmutable()->format(DateTime::RFC3339),
                'end_time' => $end->copy()->toDateTimeImmutable()->format(DateTime::RFC3339),
            ],
            $this->timezone,
        );
        $this->api->persist();

        return $id;
    }

    public function update(string $calendarId, string $eventId, string $summary, CarbonInterface $start, CarbonInterface $end): void
    {
        $this->api->UpdateCalendarEvent(
            $eventId,
            $calendarId,
            $summary,
            false,
            [
                'start_time' => $start->copy()->toDateTimeImmutable()->format(DateTime::RFC3339),
                'end_time' => $end->copy()->toDateTimeImmutable()->format(DateTime::RFC3339),
            ],
            $this->timezone,
        );
        $this->api->persist();
    }

    public function delete(string $calendarId, string $eventId): void
    {
        $this->api->DeleteCalendarEvent($eventId, $calendarId);
        $this->api->persist();
    }
}
