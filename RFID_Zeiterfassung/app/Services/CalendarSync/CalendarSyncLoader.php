<?php

namespace App\Services\CalendarSync;

use App\Models\Cardholder;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\UserLog;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Trägt die beiden Seiten eines Abgleichslaufs zusammen.
 *
 * Mitarbeiter für Mitarbeiter: dessen Stempelungen aus der Datenbank, dessen
 * Termine aus seinen Kalendern, dann durch den `CalendarComparer`. Das Ergebnis
 * ist eine Liste von Zeilen — geschrieben wird hier nichts.
 *
 * ## Warum ein Zeitbudget
 *
 * Jeder Mitarbeiter mit Kalender kostet mindestens einen HTTPS-Aufruf an Google,
 * bei vollen Kalendern mehrere, und jeder Verweis ins Leere kostet eine weitere
 * Nachfrage. Zwanzig Mitarbeiter über ein Quartal sind damit schnell jenseits
 * der dreißig Sekunden, die eine Seite hat.
 *
 * Deshalb derselbe Weg wie bei `WorkDayResource::runRecalculation()`: ein Budget
 * deutlich unter dem Limit, nach jedem Mitarbeiter geprüft — nie davor, sonst
 * käme bei knappem Budget kein einziger durch —, und wer nicht mehr drankam,
 * steht in `next`. Ein weiterer Klick setzt dort an, statt von vorn zu beginnen.
 * Die Einheit ist der Mitarbeiter und nicht der Tag, weil sich die Termine eines
 * Kalenders in einem Aufruf holen lassen, aber nicht in halben.
 *
 * ## Welche Kalender gelesen werden
 *
 * Alle, in die für diesen Mitarbeiter geschrieben worden sein kann: der an
 * seinen Karten hinterlegte (dorthin schreibt das Stempeln) und der am
 * Mitarbeiter selbst. Nur den einen zu lesen hieße, Termine zu übersehen, die
 * diese Software selbst angelegt hat.
 */
class CalendarSyncLoader
{
    public function __construct(
        private readonly CalendarEventSource $source,
        private readonly CalendarComparer $comparer,
        private readonly string $timezone = 'Europe/Berlin',
    ) {
    }

    public static function make(): self
    {
        $timezone = Setting::get('timezone', 'Europe/Berlin');

        return new self(
            app(CalendarEventSource::class),
            new CalendarComparer(toleranceMinutes: (int) Setting::get('calendar_sync_tolerance_minutes', 1)),
            $timezone,
        );
    }

    /**
     * @param  Employee[]  $employees
     * @return array{rows:SyncRow[], done:bool, next:int, units_done:int, units_total:int, errors:array<int,string>, without_calendar:int}
     */
    public function load(
        array $employees,
        CarbonInterface $from,
        CarbonInterface $to,
        float $budgetSeconds = 12.0,
        int $resumeAt = 0,
    ): array {
        $employees = array_values($employees);
        $began = microtime(true);

        $rows = [];
        $errors = [];
        $withoutCalendar = 0;
        $index = $resumeAt;

        while ($index < count($employees)) {
            $employee = $employees[$index];
            $index++;

            try {
                $result = $this->forEmployee($employee, $from, $to);
                $rows = [...$rows, ...$result['rows']];
                $withoutCalendar += $result['without_calendar'];
            } catch (Throwable $e) {
                // Ein Kalender, der nicht antwortet, darf nicht den ganzen Lauf
                // beenden — aber er wird auch nicht als „keine Termine"
                // ausgegeben, sonst sähe jede Stempelung aus wie eine ohne
                // Termin und ließe sich zum Anlegen anbieten.
                $errors[] = $employee->name.': '.$e->getMessage();
            }

            if (microtime(true) - $began >= $budgetSeconds) {
                break;
            }
        }

        return [
            'rows' => $rows,
            'done' => $index >= count($employees),
            'next' => $index,
            'units_done' => $index,
            'units_total' => count($employees),
            'errors' => $errors,
            'without_calendar' => $withoutCalendar,
        ];
    }

    /** @return array{rows:SyncRow[], without_calendar:int} */
    private function forEmployee(Employee $employee, CarbonInterface $from, CarbonInterface $to): array
    {
        $logs = UserLog::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('checkindate', [$from->toDateString(), $to->toDateString()])
            ->orderBy('checkindate')
            ->orderBy('timein')
            ->get()
            ->all();

        $calendars = self::calendarsFor($employee);

        if ($calendars === []) {
            // Ohne Kalender gibt es nichts zu vergleichen. Die Stempelungen
            // trotzdem als „kein Termin" aufzulisten wäre Lärm: es ist ja nicht
            // vorgesehen, dass dort welche entstehen.
            return ['rows' => [], 'without_calendar' => $logs === [] ? 0 : 1];
        }

        $events = [];
        foreach ($calendars as $calendarId) {
            $events = [...$events, ...$this->source->eventsBetween($calendarId, $from, $to)];
        }

        // Verweise, zu denen im Zeitfenster kein Termin liegt, einmal gezielt
        // nachfragen: nur so ist ein gelöschter von einem verschobenen Termin zu
        // unterscheiden.
        $present = [];
        foreach ($events as $event) {
            $present[$event->eventId] = true;
        }

        $deletedAnchors = [];
        foreach ($logs as $log) {
            $anchor = (string) ($log->calendarEventId ?? '');
            if ($anchor === '' || ($present[$anchor] ?? false)) {
                continue;
            }
            foreach ($calendars as $calendarId) {
                $verdict = $this->source->eventWasDeleted($calendarId, $anchor);
                if ($verdict === false) {
                    // Gibt es noch, nur anderswo — also verschoben, nicht gelöscht.
                    $deletedAnchors[$anchor] = false;
                    break;
                }
                if ($verdict === true) {
                    $deletedAnchors[$anchor] = true;
                }
            }
        }

        return [
            'rows' => $this->comparer->compare(
                $employee,
                $logs,
                $events,
                $this->timezone,
                array_filter($deletedAnchors),
            ),
            'without_calendar' => 0,
        ];
    }

    /**
     * Alle Kalender, die zu diesem Mitarbeiter gehören — ohne Doppelte.
     *
     * @return array<int,string>
     */
    public static function calendarsFor(Employee $employee): array
    {
        $ids = Cardholder::where('employee_id', $employee->id)
            ->pluck('calendarId')
            ->push($employee->calendar_id)
            ->filter(fn ($id) => filled($id))
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();

        return $ids;
    }
}
