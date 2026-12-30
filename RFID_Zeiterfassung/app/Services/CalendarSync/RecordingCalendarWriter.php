<?php

namespace App\Services\CalendarSync;

use Carbon\CarbonInterface;

/**
 * Ein Kalender, der nur mitschreibt — für Tests.
 *
 * Merkt sich jeden Aufruf, statt ihn auszuführen, damit die Richtung
 * „Zeiterfassung → Kalender" nachweisbar ist, ohne einen Termin anzulegen.
 */
class RecordingCalendarWriter implements CalendarWriter
{
    /** @var array<int, array{0:string,1:string,2:string,3:string,4:string}> */
    public array $calls = [];

    private int $counter = 0;

    public function create(string $calendarId, string $summary, CarbonInterface $start, CarbonInterface $end): ?string
    {
        $id = 'neu-'.(++$this->counter);
        $this->calls[] = ['create', $calendarId, $id, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];

        return $id;
    }

    public function update(string $calendarId, string $eventId, string $summary, CarbonInterface $start, CarbonInterface $end): void
    {
        $this->calls[] = ['update', $calendarId, $eventId, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    public function delete(string $calendarId, string $eventId): void
    {
        $this->calls[] = ['delete', $calendarId, $eventId, '', ''];
    }

    /** @return array<int,string> Nur die Art der Aufrufe, in ihrer Reihenfolge. */
    public function kinds(): array
    {
        return array_map(fn (array $call) => $call[0], $this->calls);
    }
}
