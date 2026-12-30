<?php

namespace App\Services\CalendarSync;

use App\Models\Employee;
use App\Models\UserLog;
use App\Models\UserLogChange;
use App\Services\WorktimeService;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Führt die Entscheidungen des Menschen aus — eine Zeile nach der anderen.
 *
 * Von der Gegenüberstellung getrennt, weil hier zum ersten Mal etwas geschrieben
 * wird. Zwei Dinge liegen deshalb hier und nirgends sonst:
 *
 * - **Jede Änderung an einer Stempelung läuft durch das bestehende
 *   Änderungsprotokoll.** Geschrieben wird über die normalen Model-Aufrufe,
 *   eingerahmt von `UserLogChange::because()` — der `UserLogObserver` schreibt
 *   dann von selbst mit, jetzt aber mit Grund und dem Kanal „Kalender-Abgleich".
 *   Es gibt bewusst keinen zweiten Schreibweg am Protokoll vorbei.
 * - **Was eine Zeile zulässt, entscheidet die Zeile** (`SyncRow::allowedDirections()`).
 *   Eine Richtung, die dort nicht steht, wird hier abgelehnt und nicht etwa
 *   stillschweigend ausgeführt — die Oberfläche ist keine Sicherung.
 *
 * ## Zeitbudget
 *
 * Jede Zeile nach rechts kostet einen HTTPS-Aufruf an Google, jede nach links
 * eine Neuberechnung des Arbeitszeitkontos. Beides summiert sich, und die Seite
 * hat dreißig Sekunden. Gearbeitet wird deshalb wie bei
 * `WorkDayResource::runRecalculation()`: ein Budget unterhalb des Limits, nach
 * jeder Zeile geprüft (nicht davor, sonst käme bei knappem Budget nie etwas
 * voran), und was offen bleibt, bleibt stehen — die erledigten Zeilen meldet der
 * Lauf zurück, der nächste Klick macht dort weiter.
 */
class CalendarSyncApplier
{
    public function __construct(
        private readonly CalendarWriter $writer,
        private readonly WorktimeService $worktime,
        private readonly string $timezone = 'Europe/Berlin',
    ) {
    }

    /**
     * @param  SyncRow[]  $rows  Die Zeilen des Laufs, so wie angezeigt.
     * @param  array<string,string>  $decisions  Zeilenschlüssel => Richtung.
     * @param  array<string,bool>  $alreadyDone  Zeilen aus einem vorherigen Teillauf.
     * @return array{done:bool, applied:array<string,bool>, results:array<int,array{key:string,ok:bool,message:string}>, pending:int}
     */
    public function apply(
        array $rows,
        array $decisions,
        array $alreadyDone = [],
        float $budgetSeconds = 15.0,
    ): array {
        $began = microtime(true);
        $applied = $alreadyDone;
        $results = [];
        $pending = 0;
        $exhausted = false;

        foreach ($rows as $row) {
            $direction = $decisions[$row->key] ?? SyncRow::DIRECTION_NONE;
            if ($direction === SyncRow::DIRECTION_NONE || ($applied[$row->key] ?? false)) {
                continue;
            }

            if ($exhausted) {
                $pending++;

                continue;
            }

            if (! $row->allows($direction)) {
                $results[] = [
                    'key' => $row->key,
                    'ok' => false,
                    'message' => 'Diese Richtung ist für „'.(SyncRow::DIFFS[$row->diff] ?? $row->diff)
                        .'" nicht zulässig und wurde nicht ausgeführt.',
                ];
                $applied[$row->key] = true;

                continue;
            }

            try {
                $message = $direction === SyncRow::DIRECTION_LEFT
                    ? $this->toLeft($row)
                    : $this->toRight($row);
                $results[] = ['key' => $row->key, 'ok' => true, 'message' => $message];
            } catch (Throwable $e) {
                $results[] = ['key' => $row->key, 'ok' => false, 'message' => $e->getMessage()];
            }

            $applied[$row->key] = true;

            // Erst arbeiten, dann auf die Uhr sehen — nie umgekehrt. Sonst käme
            // bei knappem Budget keine einzige Zeile durch und der Lauf träte auf
            // der Stelle.
            if (microtime(true) - $began >= $budgetSeconds) {
                $exhausted = true;
            }
        }

        return [
            'done' => $pending === 0,
            'applied' => $applied,
            'results' => $results,
            'pending' => $pending,
        ];
    }

    // --- Kalender → Zeiterfassung ----------------------------------------

    /**
     * Übernimmt den Stand des Kalenders in die Zeiterfassung.
     *
     * Das verändert einen Nachweis. Entsprechend läuft jeder Fall hier durch das
     * Änderungsprotokoll, mit einem Grund, der den Termin benennt.
     */
    private function toLeft(SyncRow $row): string
    {
        return match ($row->diff) {
            SyncRow::DIFF_TIME => $this->adoptEventTimes($row),
            SyncRow::DIFF_EVENT_DELETED => $this->dropDanglingReference($row),
            SyncRow::DIFF_ONLY_RIGHT => $this->createStampingFromEvent($row),
            default => throw new \RuntimeException('Nach links gibt es hier nichts zu übernehmen.'),
        };
    }

    private function adoptEventTimes(SyncRow $row): string
    {
        $log = $row->log;
        $event = $row->event;
        if ($log === null || $event === null) {
            throw new \RuntimeException('Zeile ohne beide Seiten.');
        }
        if ($event->allDay) {
            throw new \RuntimeException('Ganztägige Termine tragen keine Uhrzeit.');
        }

        $start = $event->start->setTimezone($this->timezone);
        $end = $event->end?->setTimezone($this->timezone);

        // Eine abgeschlossene Stempelung darf nicht halb übernommen werden: nur
        // den Beginn zu setzen, ließe eine Gehen-Zeit stehen, die davor liegt —
        // und damit einen Nachweis, der sich selbst widerspricht.
        if ($end === null && $log->card_out) {
            throw new \RuntimeException(
                'Der Termin hat kein Ende. Es nur beim Beginn zu belassen würde eine '
                .'Gehen-Zeit stehen lassen, die nicht mehr dazu passt.'
            );
        }
        if ($end !== null && ! $end->greaterThan($start)) {
            throw new \RuntimeException('Das Ende des Termins liegt nicht nach seinem Beginn.');
        }

        $before = clone $log;

        $reason = 'Aus Google Kalender übernommen: Termin '.$event->eventId
            .' ('.$start->format('d.m.Y H:i').($end ? '–'.$end->format('H:i') : '').')'
            .($row->uncertain() ? ' — Zuordnung war unsicher (geraten)' : '');

        UserLogChange::because($reason, UserLogChange::CHANNEL_CALENDAR, function () use ($log, $start, $end) {
            $log->checkindate = $start->format('Y-m-d');
            $log->timein = $start->format('H:i:s');

            // Ein Termin ohne Ende schließt keine offene Stempelung. Sie bleibt
            // offen, statt mit einer erfundenen Gehen-Zeit zu stehen.
            if ($end !== null) {
                $log->timeout = $end->format('H:i:s');
                $log->card_out = 1;
            }
            $log->save();
        });

        $this->worktime->recalculateForLog($log);
        if ($before->checkindate !== $log->checkindate) {
            $this->worktime->recalculateForLog($before);
        }

        return 'Stempelung '.$log->id.' auf '.$start->format('d.m.Y H:i')
            .($end ? '–'.$end->format('H:i') : ' (offen)').' gesetzt.';
    }

    /**
     * Der Termin ist weg, die Stempelung bleibt — nur der Verweis geht.
     *
     * Bewusst *nicht* das Löschen der Stempelung: wer im Kalender aufräumt, soll
     * keinen Arbeitszeitnachweis löschen können. Der tote Verweis muss trotzdem
     * weg, sonst meldet ihn jeder weitere Abgleichslauf erneut.
     */
    private function dropDanglingReference(SyncRow $row): string
    {
        $log = $row->log;
        if ($log === null) {
            throw new \RuntimeException('Zeile ohne Stempelung.');
        }

        $reason = 'Verweis auf gelöschten Google-Termin '.(string) $log->calendarEventId.' gelöst; '
            .'die Stempelung selbst bleibt unverändert.';

        UserLogChange::because($reason, UserLogChange::CHANNEL_CALENDAR, function () use ($log) {
            $log->calendarEventId = null;
            $log->save();
        });

        return 'Verweis der Stempelung '.$log->id.' gelöst; die Zeiten bleiben, wie sie waren.';
    }

    /**
     * Macht aus einem Termin eine Stempelung.
     *
     * Der heikelste Fall des ganzen Abgleichs: hier entsteht ein Beleg für
     * Arbeitszeit aus einem Kalendereintrag, den jemand beliebig verschoben haben
     * kann. Deshalb passiert das nur, wenn ein Mensch es für genau diese Zeile
     * gewählt hat — nie als Vorbelegung und nie in der Breite. `source` hält
     * fest, woher die Stempelung stammt, und das Änderungsprotokoll nennt den
     * Termin beim Namen.
     */
    private function createStampingFromEvent(SyncRow $row): string
    {
        $event = $row->event;
        if ($event === null) {
            throw new \RuntimeException('Zeile ohne Termin.');
        }
        if ($event->allDay || $event->end === null) {
            throw new \RuntimeException('Ohne Anfang und Ende lässt sich keine Stempelung bilden.');
        }

        $start = $event->start->setTimezone($this->timezone);
        $end = $event->end->setTimezone($this->timezone);

        if (! $end->greaterThan($start)) {
            throw new \RuntimeException('Das Ende des Termins liegt nicht nach seinem Beginn.');
        }

        $reason = 'Aus Google-Termin '.$event->eventId.' angelegt ('
            .($event->summary !== '' ? $event->summary : 'ohne Betreff').', '
            .$start->format('d.m.Y H:i').'–'.$end->format('H:i').')';

        $log = UserLogChange::because($reason, UserLogChange::CHANNEL_CALENDAR, fn () => UserLog::create([
            'employee_id' => $row->employeeId,
            // Ohne Karte entstanden; die Herkunft steht in `source`.
            'card_uid' => '',
            'device_uid' => 'Kalender',
            'device_dep' => 'Kalender',
            'checkindate' => $start->format('Y-m-d'),
            'timein' => $start->format('H:i:s'),
            'timeout' => $end->format('H:i:s'),
            'card_out' => 1,
            'calendarEventId' => $event->eventId,
            'source' => UserLog::SOURCE_CALENDAR,
        ]));

        $this->worktime->recalculateForLog($log);

        return 'Stempelung '.$log->id.' aus dem Termin angelegt ('
            .$start->format('d.m.Y H:i').'–'.$end->format('H:i').').';
    }

    // --- Zeiterfassung → Kalender ----------------------------------------

    private function toRight(SyncRow $row): string
    {
        return match ($row->diff) {
            SyncRow::DIFF_TIME => $this->pushTimes($row),
            SyncRow::DIFF_ONLY_LEFT, SyncRow::DIFF_EVENT_DELETED => $this->createEvent($row),
            SyncRow::DIFF_ONLY_RIGHT => $this->deleteEvent($row),
            default => throw new \RuntimeException('Nach rechts gibt es hier nichts zu übernehmen.'),
        };
    }

    private function pushTimes(SyncRow $row): string
    {
        $log = $row->log;
        $event = $row->event;
        if ($log === null || $event === null || $row->logStart === null) {
            throw new \RuntimeException('Zeile ohne beide Seiten.');
        }

        [$start, $end] = $this->windowToWrite($row);

        $this->writer->update(
            $event->calendarId,
            $event->eventId,
            $this->summaryFor($row),
            $start,
            $end,
        );

        // Eine über die Vermutung gefundene Verbindung wird bei dieser
        // Gelegenheit fest: ab jetzt ist sie ein Anker und muss nie wieder
        // geraten werden.
        if ((string) $log->calendarEventId !== $event->eventId) {
            UserLogChange::because(
                'Verweis auf Google-Termin '.$event->eventId.' gesetzt (Abgleich, Zuordnung bestätigt)',
                UserLogChange::CHANNEL_CALENDAR,
                function () use ($log, $event) {
                    $log->calendarEventId = $event->eventId;
                    $log->save();
                },
            );
        }

        return 'Termin '.$event->eventId.' auf '.$start->format('d.m.Y H:i').'–'.$end->format('H:i').' gesetzt.';
    }

    private function createEvent(SyncRow $row): string
    {
        $log = $row->log;
        if ($log === null) {
            throw new \RuntimeException('Zeile ohne Stempelung.');
        }

        $calendarId = self::calendarFor($row);
        if ($calendarId === null) {
            throw new \RuntimeException('Für diesen Mitarbeiter ist kein Google-Kalender hinterlegt.');
        }

        [$start, $end] = $this->windowToWrite($row);

        $eventId = $this->writer->create($calendarId, $this->summaryFor($row), $start, $end);
        if ($eventId === null) {
            throw new \RuntimeException('Google hat keinen Termin angelegt.');
        }

        UserLogChange::because(
            'Google-Termin '.$eventId.' aus der Stempelung angelegt (Abgleich)',
            UserLogChange::CHANNEL_CALENDAR,
            function () use ($log, $eventId) {
                $log->calendarEventId = $eventId;
                $log->save();
            },
        );

        return 'Termin für Stempelung '.$log->id.' angelegt ('.$start->format('d.m.Y H:i').'–'.$end->format('H:i').').';
    }

    private function deleteEvent(SyncRow $row): string
    {
        $event = $row->event;
        if ($event === null) {
            throw new \RuntimeException('Zeile ohne Termin.');
        }

        $this->writer->delete($event->calendarId, $event->eventId);

        return 'Termin '.$event->eventId.' gelöscht.';
    }

    /**
     * Welches Zeitfenster in den Kalender geschrieben wird.
     *
     * Eine offene Stempelung hat kein Ende. Statt eines erfundenen bekommt sie
     * dieselben fünf Minuten, mit denen auch das Einstempeln einen Termin
     * eröffnet — er wird beim Ausstempeln ohnehin nachgezogen.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function windowToWrite(SyncRow $row): array
    {
        $start = $row->logStart;
        if ($start === null) {
            throw new \RuntimeException('Die Stempelung hat keine Beginnzeit.');
        }

        return [$start, $row->logEnd ?? $start->addMinutes(5)];
    }

    /** Derselbe Betreff, den auch das normale Stempeln schreibt. */
    private function summaryFor(SyncRow $row): string
    {
        return $row->employeeName.' Arbeitszeit';
    }

    /**
     * Der Kalender, in den für diese Zeile geschrieben wird.
     *
     * Ein bereits vorhandener Termin entscheidet selbst, in welchem Kalender er
     * liegt. Sonst gilt der Kalender der Karte, mit der gestempelt wurde — denn
     * dorthin hätte auch das Einstempeln geschrieben —, und erst danach der am
     * Mitarbeiter hinterlegte.
     */
    public static function calendarFor(SyncRow $row): ?string
    {
        if ($row->event !== null) {
            return $row->event->calendarId;
        }

        $log = $row->log;
        if ($log !== null && $log->card_uid) {
            $fromCard = \App\Models\Cardholder::where('card_uid', $log->card_uid)->value('calendarId');
            if (filled($fromCard)) {
                return $fromCard;
            }
        }

        $employee = Employee::find($row->employeeId);

        return filled($employee?->calendar_id) ? $employee->calendar_id : null;
    }
}
