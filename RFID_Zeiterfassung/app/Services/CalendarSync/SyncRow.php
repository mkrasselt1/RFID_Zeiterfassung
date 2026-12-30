<?php

namespace App\Services\CalendarSync;

use App\Models\UserLog;
use Carbon\CarbonImmutable;

/**
 * Eine Zeile der Gegenüberstellung: links die Zeiterfassung, rechts der
 * Kalender, dazwischen die erkannte Abweichung.
 *
 * Eine Seite darf leer sein — genau das sind die interessanten Fälle. Welche
 * Richtungen angeboten werden dürfen, hängt an der Abweichung und steckt in
 * `allowedDirections()`; die Seite fragt nur noch ab, sie entscheidet nicht
 * selbst.
 */
readonly class SyncRow
{
    /** Beide Seiten vorhanden und inhaltlich gleich. */
    public const DIFF_IN_SYNC = 'in_sync';

    /** Beide Seiten vorhanden, die Zeiten gehen auseinander. */
    public const DIFF_TIME = 'time';

    /** Nur links: eine Stempelung, zu der nie ein Termin angelegt wurde. */
    public const DIFF_ONLY_LEFT = 'only_left';

    /** Nur links: der Verweis zeigt auf einen Termin, den es nicht mehr gibt. */
    public const DIFF_EVENT_DELETED = 'event_deleted';

    /** Nur links: Verweis vorhanden, Termin im Zeitraum nicht gefunden, Nachfrage offen. */
    public const DIFF_EVENT_UNRESOLVED = 'event_unresolved';

    /** Nur rechts: ein Termin ohne zugehörige Stempelung. */
    public const DIFF_ONLY_RIGHT = 'only_right';

    public const DIFFS = [
        self::DIFF_IN_SYNC => 'Gleich',
        self::DIFF_TIME => 'Zeiten weichen ab',
        self::DIFF_ONLY_LEFT => 'Kein Termin',
        self::DIFF_EVENT_DELETED => 'Termin gelöscht',
        self::DIFF_EVENT_UNRESOLVED => 'Termin nicht auffindbar',
        self::DIFF_ONLY_RIGHT => 'Keine Stempelung',
    ];

    /** Über `users_logs.calendarEventId` zugeordnet — der harte Anker. */
    public const MATCH_ANCHOR = 'anchor';

    /** Über Tag und Zeitüberschneidung geraten — unsicher. */
    public const MATCH_HEURISTIC = 'heuristic';

    /** Gar nicht zugeordnet, weil eine Seite fehlt. */
    public const MATCH_NONE = 'none';

    public const DIRECTION_NONE = 'none';

    /** Kalender → Zeiterfassung. Verändert einen Nachweis. */
    public const DIRECTION_LEFT = 'to_left';

    /** Zeiterfassung → Kalender. */
    public const DIRECTION_RIGHT = 'to_right';

    public function __construct(
        public string $key,
        public int $employeeId,
        public string $employeeName,
        public ?UserLog $log,
        public ?CalendarEvent $event,
        public string $diff,
        public string $match,
        public ?CarbonImmutable $logStart = null,
        public ?CarbonImmutable $logEnd = null,
        /** Die Stempelung läuft noch (nicht ausgestempelt). */
        public bool $logOpen = false,
        /** Abweichung in Minuten: [Beginn, Ende]; null, wo nicht vergleichbar. */
        public ?int $startDeltaMinutes = null,
        public ?int $endDeltaMinutes = null,
        /** Klartext für den Menschen: was hier eigentlich los ist. */
        public string $note = '',
    ) {
    }

    /**
     * Der Schlüssel einer Zeile — eindeutig und als Formularpfad brauchbar.
     *
     * Letzteres ist kein Schönheitswunsch: die Richtungsauswahl hängt über
     * `wire:model="decisions.<Schlüssel>"` daran, und Livewire liest einen Punkt
     * im Pfad als Verschachtelung. Eine Google-Kalender-ID wie
     * `name@group.calendar.google.com` steckt voller Punkte und würde den Pfad
     * zerlegen — die Auswahl käme nie an. Lesbarer Teil plus kurze Prüfsumme:
     * im Protokoll wiedererkennbar, als Pfad unverfänglich.
     */
    public static function makeKey(?int $logId, ?string $calendarId, ?string $eventId): string
    {
        $readable = 'log'.($logId ?? '0')
            .'-ev'.preg_replace('/[^A-Za-z0-9_-]/', '', (string) $eventId);

        return $readable.'-'.substr(md5(($logId ?? '').'|'.$calendarId.'|'.$eventId), 0, 8);
    }

    /**
     * Zuordnung nur geraten? Dann darf nichts stillschweigend passieren.
     *
     * Ein Anker ist eine von dieser Software selbst geschriebene Verbindung.
     * Alles andere ist eine Vermutung aus „gleicher Tag, Zeiten überschneiden
     * sich" — die kann den falschen Termin treffen, etwa wenn jemand parallel
     * eine Besprechung im Kalender hat.
     */
    public function uncertain(): bool
    {
        return $this->match !== self::MATCH_ANCHOR;
    }

    /**
     * Welche Richtungen diese Zeile überhaupt zulässt.
     *
     * Die eine Regel, die hier alles trägt: **aus einer fehlenden Seite rechts
     * folgt nie das Löschen links.** Die Zeiterfassung ist der führende Beleg
     * für Arbeitszeit; wer seinen Kalender aufräumt, darf damit keinen Nachweis
     * löschen. Umgekehrt ist der Kalender nur eine Anzeige und darf dem Stand
     * der Zeiterfassung folgen, Löschen eingeschlossen — aber nur bei Terminen,
     * die diese Software erkennbar selbst angelegt hat.
     */
    public function allowedDirections(): array
    {
        return match ($this->diff) {
            self::DIFF_TIME => [self::DIRECTION_LEFT, self::DIRECTION_RIGHT],

            // Termin nachtragen. Nach links gäbe es nur das Löschen der
            // Stempelung — ausgeschlossen.
            self::DIFF_ONLY_LEFT => [self::DIRECTION_RIGHT],

            // Links heißt hier ausnahmsweise nicht „Zeit übernehmen", sondern
            // „den toten Verweis lösen": die Stempelung bleibt, sie weiß nur
            // nichts mehr von einem Termin. Rechts legt ihn neu an.
            self::DIFF_EVENT_DELETED => [self::DIRECTION_LEFT, self::DIRECTION_RIGHT],

            // Ein Termin ohne Stempelung. Nach links wäre eine Stempelung aus
            // dem Nichts — nur auf ausdrückliche Wahl, Zeile für Zeile. Nach
            // rechts das Löschen des Termins, und das nur bei einem, den diese
            // Software erkennbar selbst geschrieben hat.
            self::DIFF_ONLY_RIGHT => $this->event?->looksLikeWorktimeEvent()
                ? [self::DIRECTION_LEFT, self::DIRECTION_RIGHT]
                : [self::DIRECTION_LEFT],

            // Gleich, oder noch nicht geklärt: nichts anzubieten.
            default => [],
        };
    }

    public function allows(string $direction): bool
    {
        return $direction === self::DIRECTION_NONE
            || in_array($direction, $this->allowedDirections(), true);
    }

    /** Die größere der beiden Zeitabweichungen, für Sortierung und Anzeige. */
    public function worstDeltaMinutes(): int
    {
        return max(abs($this->startDeltaMinutes ?? 0), abs($this->endDeltaMinutes ?? 0));
    }

    /**
     * Die Zeile als reine Werte — das, was zwischen Anzeigen und Übernehmen
     * überlebt.
     *
     * Der Abgleich zeigt erst und schreibt später, und dazwischen liegt ein
     * Seitenaufruf. Die Zeilen dafür neu zu erheben hieße, Google ein zweites
     * Mal zu fragen und möglicherweise etwas anderes zu übernehmen, als der
     * Mensch vor sich hatte. Stattdessen reist die Zeile als Wertesatz mit.
     *
     * `fingerprint` hält fest, wie die Stempelung beim Anzeigen aussah. Hat sie
     * sich seither geändert — jemand anderes hat sie korrigiert —, wird die
     * Übernahme abgelehnt statt blind über die fremde Änderung zu schreiben.
     */
    public function toState(): array
    {
        return [
            'key' => $this->key,
            'employee_id' => $this->employeeId,
            'employee_name' => $this->employeeName,
            'log_id' => $this->log?->id,
            'fingerprint' => self::fingerprintOf($this->log),
            'event' => $this->event === null ? null : [
                'calendar_id' => $this->event->calendarId,
                'event_id' => $this->event->eventId,
                'summary' => $this->event->summary,
                'start' => $this->event->start->toIso8601String(),
                'end' => $this->event->end?->toIso8601String(),
                'cancelled' => $this->event->cancelled,
                'all_day' => $this->event->allDay,
            ],
            'diff' => $this->diff,
            'match' => $this->match,
            // Einmal beim Vergleich bestimmt statt bei jeder Darstellung neu:
            // `fromState()` holt die Stempelung aus der Datenbank, und das wäre
            // je Zeile eine Abfrage, nur um dieselbe Antwort zu bekommen.
            'allowed' => $this->allowedDirections(),
            'log_start' => $this->logStart?->toIso8601String(),
            'log_end' => $this->logEnd?->toIso8601String(),
            'log_open' => $this->logOpen,
            'start_delta' => $this->startDeltaMinutes,
            'end_delta' => $this->endDeltaMinutes,
            'note' => $this->note,
        ];
    }

    /**
     * Zurück aus den Werten, mit frisch geladener Stempelung.
     *
     * Ist die Stempelung inzwischen gelöscht oder verändert worden, kommt `null`
     * — der Aufrufer meldet das, statt eine überholte Entscheidung auszuführen.
     */
    public static function fromState(array $state, string $timezone = 'Europe/Berlin'): ?self
    {
        $log = null;
        if (($state['log_id'] ?? null) !== null) {
            $log = UserLog::find($state['log_id']);
            if ($log === null || self::fingerprintOf($log) !== ($state['fingerprint'] ?? null)) {
                return null;
            }
        }

        $event = null;
        if (is_array($state['event'] ?? null)) {
            $raw = $state['event'];
            $event = new CalendarEvent(
                calendarId: (string) $raw['calendar_id'],
                eventId: (string) $raw['event_id'],
                summary: (string) $raw['summary'],
                start: CarbonImmutable::parse($raw['start'])->setTimezone($timezone),
                end: $raw['end'] === null ? null : CarbonImmutable::parse($raw['end'])->setTimezone($timezone),
                cancelled: (bool) $raw['cancelled'],
                allDay: (bool) $raw['all_day'],
            );
        }

        return new self(
            key: (string) $state['key'],
            employeeId: (int) $state['employee_id'],
            employeeName: (string) $state['employee_name'],
            log: $log,
            event: $event,
            diff: (string) $state['diff'],
            match: (string) $state['match'],
            logStart: ($state['log_start'] ?? null) ? CarbonImmutable::parse($state['log_start'])->setTimezone($timezone) : null,
            logEnd: ($state['log_end'] ?? null) ? CarbonImmutable::parse($state['log_end'])->setTimezone($timezone) : null,
            logOpen: (bool) ($state['log_open'] ?? false),
            startDeltaMinutes: $state['start_delta'] ?? null,
            endDeltaMinutes: $state['end_delta'] ?? null,
            note: (string) ($state['note'] ?? ''),
        );
    }

    /** Woran eine zwischenzeitlich veränderte Stempelung erkannt wird. */
    private static function fingerprintOf(?UserLog $log): ?string
    {
        return $log === null ? null : md5(implode('|', [
            $log->checkindate, $log->timein, $log->timeout,
            (int) $log->card_out, (string) $log->calendarEventId, (int) $log->employee_id,
        ]));
    }
}
