<?php

namespace App\Services\CalendarSync;

use App\Models\Employee;
use App\Models\UserLog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;

/**
 * Stellt Stempelungen und Kalendertermine gegenüber.
 *
 * Reine Rechenarbeit: herein kommen Stempelungen und Termine, heraus kommen
 * Zeilen. Kein Google, keine Datenbank-Schreibzugriffe, kein Netz — damit genau
 * das prüfbar bleibt, woran der Abgleich hängt. Das Holen der Termine macht
 * `CalendarEventSource`, das Übernehmen `CalendarSyncApplier`.
 *
 * ## Woran eine Abweichung erkannt wird
 *
 * In zwei Durchgängen, und die Reihenfolge ist der Punkt:
 *
 * 1. **Anker.** `users_logs.calendarEventId` ist die Verbindung, die diese
 *    Software beim Einstempeln selbst geschrieben hat. Wo sie steht, ist die
 *    Zuordnung sicher, und nur dort darf eine Abweichung ohne Warnung als
 *    solche gelten.
 * 2. **Vermutung.** Was danach auf beiden Seiten übrig bleibt, wird über
 *    gleichen Tag und überschneidende Zeiten gepaart. Das kann danebengreifen
 *    — eine Besprechung am Vormittag sieht aus wie die Arbeitszeit, in der sie
 *    liegt. Jede so entstandene Zeile ist deshalb als unsicher gekennzeichnet
 *    (`SyncRow::uncertain()`) und wird nie vorbelegt.
 *
 * Gepaart wird in der Vermutungsrunde nach der größten Überschneidung, nicht
 * nach der ersten Fundstelle: sonst entschiede die Sortierung darüber, welcher
 * von zwei Terminen an einem Tag die Stempelung bekommt.
 *
 * ## Toleranz
 *
 * Verglichen wird auf die Minute. Ein Termin, dessen Ende beim Einstempeln auf
 * „plus fünf Minuten" gesetzt und beim Ausstempeln nachgezogen wurde, weicht
 * schon durch Rundung um Sekunden ab; daraus eine Abweichung zu machen hieße,
 * jeden Tag als abweichend zu melden. Voreingestellt ist eine Minute.
 */
class CalendarComparer
{
    public function __construct(
        /** Ab wann eine Zeitdifferenz als Abweichung zählt. */
        public int $toleranceMinutes = 1,
    ) {
    }

    /**
     * @param  UserLog[]  $logs  Stempelungen des Mitarbeiters im Zeitraum.
     * @param  CalendarEvent[]  $events  Termine seiner Kalender im Zeitraum.
     * @param  array<string,bool>  $deletedAnchors  Event-IDs, die nachweislich gelöscht sind.
     * @return SyncRow[]
     */
    public function compare(
        Employee $employee,
        array $logs,
        array $events,
        DateTimeZone|string $timezone = 'Europe/Berlin',
        array $deletedAnchors = [],
    ): array {
        $rows = [];

        /** @var array<string,CalendarEvent> $byId */
        $byId = [];
        foreach ($events as $event) {
            $byId[$event->eventId] = $event;
        }

        $usedEvents = [];
        $unanchoredLogs = [];

        // --- 1. Durchgang: der harte Anker ----------------------------------
        foreach ($logs as $log) {
            $anchor = (string) ($log->calendarEventId ?? '');
            if ($anchor === '') {
                $unanchoredLogs[] = $log;

                continue;
            }

            $event = $byId[$anchor] ?? null;
            if ($event !== null && ! $event->cancelled) {
                $usedEvents[$anchor] = true;
                $rows[] = $this->pair($employee, $log, $event, SyncRow::MATCH_ANCHOR, $timezone);

                continue;
            }

            // Verweis vorhanden, Termin nicht (mehr) da. Abgesagt oder von der
            // Nachfrage als gelöscht bestätigt: gelöscht. Sonst offen — er kann
            // ebenso gut aus dem Zeitraum heraus verschoben worden sein, und das
            // darf nicht als Löschung durchgehen.
            if ($event !== null) {
                $usedEvents[$anchor] = true;
            }
            $known = ($event !== null && $event->cancelled) || ($deletedAnchors[$anchor] ?? false);

            $rows[] = $this->leftOnly(
                $employee,
                $log,
                $known ? SyncRow::DIFF_EVENT_DELETED : SyncRow::DIFF_EVENT_UNRESOLVED,
                SyncRow::MATCH_ANCHOR,
                $timezone,
                $known
                    ? 'Der Termin wurde im Kalender gelöscht. Die Stempelung bleibt — sie ist '
                        .'der Beleg. Nach links löst nur den toten Verweis, nach rechts legt den '
                        .'Termin neu an.'
                    : 'Der Verweis zeigt auf einen Termin, der im gewählten Zeitraum nicht '
                        .'auftaucht. Er kann gelöscht, aber auch aus dem Zeitraum heraus '
                        .'verschoben worden sein — solange das nicht geklärt ist, wird hier '
                        .'nichts angeboten.',
            );
        }

        // --- 2. Durchgang: Vermutung über Tag und Überschneidung -------------
        $free = array_values(array_filter(
            $events,
            fn (CalendarEvent $e) => ! ($usedEvents[$e->eventId] ?? false) && ! $e->cancelled,
        ));

        foreach ($unanchoredLogs as $log) {
            [$start, $end] = $this->logWindow($log, $timezone);
            if ($start === null) {
                continue;
            }

            $best = null;
            $bestScore = 0;
            foreach ($free as $index => $candidate) {
                if ($candidate->allDay || $candidate->start->toDateString() !== $start->toDateString()) {
                    continue;
                }
                $overlap = $this->overlapMinutes($start, $end, $candidate->start, $candidate->end);
                if ($overlap <= 0) {
                    continue;
                }
                // Ein Termin, der nach Arbeitszeit aussieht, schlägt jeden
                // fremden — sonst bekäme eine Stempelung den Zahnarzttermin
                // zugeordnet, nur weil der länger in sie hineinragt als der
                // umbenannte Arbeitszeit-Termin daneben.
                $score = $overlap + ($candidate->looksLikeWorktimeEvent() ? 1_000_000 : 0);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $index;
                }
            }

            if ($best === null) {
                $rows[] = $this->leftOnly(
                    $employee,
                    $log,
                    SyncRow::DIFF_ONLY_LEFT,
                    SyncRow::MATCH_NONE,
                    $timezone,
                    'Zu dieser Stempelung gibt es keinen Termin. Nach rechts legt einen an; '
                        .'nach links gäbe es nur das Löschen der Stempelung, und das wird hier '
                        .'nicht angeboten.',
                );

                continue;
            }

            $event = $free[$best];
            unset($free[$best]);
            $usedEvents[$event->eventId] = true;

            $rows[] = $this->pair($employee, $log, $event, SyncRow::MATCH_HEURISTIC, $timezone);
        }

        // --- Übrige Termine: rechts etwas, links nichts ----------------------
        foreach ($events as $event) {
            if (($usedEvents[$event->eventId] ?? false) || $event->cancelled) {
                continue;
            }

            $rows[] = new SyncRow(
                key: SyncRow::makeKey(null, $event->calendarId, $event->eventId),
                employeeId: (int) $employee->id,
                employeeName: (string) $employee->name,
                log: null,
                event: $event,
                diff: SyncRow::DIFF_ONLY_RIGHT,
                match: SyncRow::MATCH_NONE,
                note: $event->looksLikeWorktimeEvent()
                    ? 'Ein Arbeitszeit-Termin ohne Stempelung. Entweder wurde die Stempelung '
                        .'gelöscht, oder der Termin stammt nicht aus dieser Zeiterfassung. Nach '
                        .'links legt eine Stempelung an (Quelle: Kalender), nach rechts löscht '
                        .'den Termin.'
                    : 'Ein Termin, der nach keiner Arbeitszeit aussieht. Löschen wird hier nicht '
                        .'angeboten — fremde Termine gehen diese Software nichts an. Nach links '
                        .'ließe sich daraus eine Stempelung machen, wenn das wirklich gewollt ist.',
            );
        }

        return $this->sort($rows);
    }

    /** Beide Seiten da: gleich oder nicht? */
    private function pair(
        Employee $employee, UserLog $log, CalendarEvent $event, string $match, DateTimeZone|string $timezone
    ): SyncRow {
        [$start, $end] = $this->logWindow($log, $timezone);

        $startDelta = $start !== null ? $this->deltaMinutes($start, $event->start) : null;
        // Eine offene Stempelung hat kein Ende. Es gegen das Termin-Ende zu
        // halten würde jede laufende Schicht als Abweichung melden, obwohl dort
        // schlicht noch nichts feststeht.
        $endDelta = ($end !== null && $event->end !== null) ? $this->deltaMinutes($end, $event->end) : null;

        $differs = abs($startDelta ?? 0) > $this->toleranceMinutes
            || abs($endDelta ?? 0) > $this->toleranceMinutes;

        $note = match (true) {
            $event->allDay => 'Ganztägiger Termin — ein Zeitvergleich ist damit nicht möglich.',
            $match === SyncRow::MATCH_HEURISTIC && ! $event->looksLikeWorktimeEvent() =>
                'Zuordnung geraten, und der Termin sieht nicht nach Arbeitszeit aus — hier '
                    .'überschneidet sich nur irgendein Eintrag mit der Stempelung. Nach links '
                    .'übernehmen hieße, die Arbeitszeit auf diesen fremden Termin zu setzen.',
            $match === SyncRow::MATCH_HEURISTIC => 'Zuordnung geraten: gleicher Tag, Zeiten '
                .'überschneiden sich. Es gibt keinen Verweis, der das bestätigt — vor dem '
                .'Übernehmen prüfen, ob wirklich derselbe Vorgang gemeint ist.',
            $end === null => 'Noch nicht ausgestempelt; verglichen wird nur der Beginn.',
            $differs => 'Beide Seiten vorhanden, die Zeiten gehen auseinander.',
            default => '',
        };

        return new SyncRow(
            key: SyncRow::makeKey((int) $log->id, $event->calendarId, $event->eventId),
            employeeId: (int) $employee->id,
            employeeName: (string) $employee->name,
            log: $log,
            event: $event,
            diff: ($differs && ! $event->allDay) ? SyncRow::DIFF_TIME : SyncRow::DIFF_IN_SYNC,
            match: $match,
            logStart: $start,
            logEnd: $end,
            logOpen: ! $log->card_out,
            startDeltaMinutes: $startDelta,
            endDeltaMinutes: $endDelta,
            note: $note,
        );
    }

    private function leftOnly(
        Employee $employee, UserLog $log, string $diff, string $match, DateTimeZone|string $timezone, string $note
    ): SyncRow {
        [$start, $end] = $this->logWindow($log, $timezone);

        return new SyncRow(
            key: SyncRow::makeKey((int) $log->id, null, null),
            employeeId: (int) $employee->id,
            employeeName: (string) $employee->name,
            log: $log,
            event: null,
            diff: $diff,
            match: $match,
            logStart: $start,
            logEnd: $end,
            logOpen: ! $log->card_out,
            note: $note,
        );
    }

    /**
     * Beginn und Ende einer Stempelung als Zeitpunkte.
     *
     * `checkindate` und `timein` stehen als Ortszeit in der Datenbank — so, wie
     * der Leser sie geschrieben hat. Sie werden deshalb *in* der Betriebs-
     * Zeitzone gelesen, nicht in sie umgerechnet. Ein `timeout` von 00:00:00 bei
     * offener Stempelung ist kein Mitternacht, sondern „noch nichts".
     *
     * Eine Schicht über Mitternacht trägt ein Ende, das vor ihrem Beginn liegt;
     * dann gehört der Tag danach dazu.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    public function logWindow(UserLog $log, DateTimeZone|string $timezone): array
    {
        $date = substr((string) $log->checkindate, 0, 10);
        if ($date === '' || ! $log->timein) {
            return [null, null];
        }

        $start = CarbonImmutable::parse($date.' '.$log->timein, $timezone);

        if (! $log->card_out || ! $log->timeout || $log->timeout === '00:00:00') {
            return [$start, null];
        }

        $end = CarbonImmutable::parse($date.' '.$log->timeout, $timezone);
        if ($end->lt($start)) {
            $end = $end->addDay();
        }

        return [$start, $end];
    }

    /** Abweichung in ganzen Minuten, gerundet — positiv heißt: rechts ist später. */
    private function deltaMinutes(CarbonInterface $left, CarbonInterface $right): int
    {
        return (int) round(($right->getTimestamp() - $left->getTimestamp()) / 60);
    }

    /** Überschneidung zweier Zeitfenster in Minuten; offene Enden zählen als Punkt. */
    private function overlapMinutes(
        CarbonInterface $aStart, ?CarbonInterface $aEnd, CarbonInterface $bStart, ?CarbonInterface $bEnd
    ): int {
        // Ohne Ende lässt sich keine Fläche messen. Damit eine offene Stempelung
        // trotzdem einen Termin finden kann, zählt dann die Nähe der Beginnzeiten:
        // je dichter beieinander, desto besser — gedeckelt auf eine Stunde.
        if ($aEnd === null || $bEnd === null) {
            $apart = abs($aStart->getTimestamp() - $bStart->getTimestamp()) / 60;

            return (int) max(0, 60 - $apart);
        }

        $start = max($aStart->getTimestamp(), $bStart->getTimestamp());
        $end = min($aEnd->getTimestamp(), $bEnd->getTimestamp());

        return (int) max(0, ($end - $start) / 60);
    }

    /**
     * Zuerst, was dringend ist.
     *
     * Wer die Seite öffnet, will nicht scrollen: Abweichungen zuerst, dann die
     * fehlenden Seiten, Übereinstimmungen zuletzt. Innerhalb davon nach Datum,
     * damit zwei Läufe dieselbe Reihenfolge ergeben.
     */
    private function sort(array $rows): array
    {
        $weight = [
            SyncRow::DIFF_TIME => 0,
            SyncRow::DIFF_EVENT_DELETED => 1,
            SyncRow::DIFF_ONLY_RIGHT => 2,
            SyncRow::DIFF_ONLY_LEFT => 3,
            SyncRow::DIFF_EVENT_UNRESOLVED => 4,
            SyncRow::DIFF_IN_SYNC => 5,
        ];

        usort($rows, function (SyncRow $a, SyncRow $b) use ($weight) {
            $byDiff = ($weight[$a->diff] ?? 9) <=> ($weight[$b->diff] ?? 9);
            if ($byDiff !== 0) {
                return $byDiff;
            }
            $aAt = $a->logStart ?? $a->event?->start;
            $bAt = $b->logStart ?? $b->event?->start;

            return ($aAt?->getTimestamp() ?? 0) <=> ($bAt?->getTimestamp() ?? 0)
                ?: strcmp($a->key, $b->key);
        });

        return $rows;
    }
}
