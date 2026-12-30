<?php

namespace Tests\Feature;

use App\Models\Cardholder;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\UserLog;
use App\Models\UserLogChange;
use App\Services\CalendarSync\ArrayCalendarEventSource;
use App\Services\CalendarSync\CalendarComparer;
use App\Services\CalendarSync\CalendarEvent;
use App\Services\CalendarSync\CalendarEventSource;
use App\Services\CalendarSync\CalendarSyncApplier;
use App\Services\CalendarSync\CalendarSyncLoader;
use App\Services\CalendarSync\CalendarWriter;
use App\Services\CalendarSync\RecordingCalendarWriter;
use App\Services\CalendarSync\SyncRow;
use App\Services\WorktimeService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Der Abgleich zwischen Zeiterfassung und Google Kalender.
 *
 * Alles hier läuft ohne Netz: die rechte Seite kommt aus
 * `ArrayCalendarEventSource`, Schreibzugriffe landen in
 * `RecordingCalendarWriter`. Genau dafür hängt der Abgleich an Schnittstellen
 * und nicht an `GoogleCalendarApi` — gegen die echte API ließe sich hier nichts
 * prüfen.
 */
class CalendarSyncTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Europe/Berlin';

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Holiday::flushCache();
        \App\Services\BalanceFormat::forget();
        Setting::flushCache();
    }

    // --- Gerüst -----------------------------------------------------------

    private function makeEmployee(
        string $email = 'kal@example.de',
        ?string $calendar = 'kal@group.calendar.google.com',
        string $role = Employee::ROLE_EMPLOYEE,
    ): Employee {
        return Employee::create([
            'name' => 'Kalli Kalender',
            'email' => $email,
            'password' => Hash::make('secret123'),
            'role' => $role,
            'is_active' => true,
            'calendar_id' => $calendar,
        ]);
    }

    private function makeLog(Employee $employee, string $date, string $in, ?string $out, ?string $eventId = null, string $source = UserLog::SOURCE_CARD): UserLog
    {
        return UserLog::withoutEvents(fn () => UserLog::create([
            'employee_id' => $employee->id,
            'card_uid' => 'CAFE01',
            'device_uid' => 'a1b2c3d4e5f60718',
            'device_dep' => 'All',
            'checkindate' => $date,
            'timein' => $in,
            'timeout' => $out ?? '00:00:00',
            'card_out' => $out !== null,
            'calendarEventId' => $eventId,
            'source' => $source,
        ]));
    }

    private function event(string $id, string $start, ?string $end, string $summary = 'Kalli Kalender Arbeitszeit', bool $cancelled = false, bool $allDay = false): CalendarEvent
    {
        return new CalendarEvent(
            calendarId: 'kal@group.calendar.google.com',
            eventId: $id,
            summary: $summary,
            start: CarbonImmutable::parse($start, self::TZ),
            end: $end === null ? null : CarbonImmutable::parse($end, self::TZ),
            cancelled: $cancelled,
            allDay: $allDay,
        );
    }

    /** @return SyncRow[] */
    private function compare(Employee $employee, array $logs, array $events, array $deleted = []): array
    {
        return (new CalendarComparer)->compare($employee, $logs, $events, self::TZ, $deleted);
    }

    /** Die Zeile zu einer bestimmten Stempelung und/oder einem bestimmten Termin. */
    private function rowFor(array $rows, ?int $logId, ?string $eventId): SyncRow
    {
        $key = SyncRow::makeKey($logId, $eventId === null ? null : 'kal@group.calendar.google.com', $eventId);
        foreach ($rows as $row) {
            if ($row->key === $key) {
                return $row;
            }
        }
        $this->fail('Keine Zeile für Stempelung '.var_export($logId, true).' / Termin '.var_export($eventId, true).'.');
    }

    // --- Abweichungserkennung ---------------------------------------------

    /** Der Anker trägt: gleiche Zeiten auf beiden Seiten sind keine Abweichung. */
    public function test_anchored_event_with_matching_times_is_in_sync(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $rows = $this->compare($employee, [$log], [$this->event('ev-1', '2026-06-08 08:00', '2026-06-08 16:30')]);

        $this->assertCount(1, $rows);
        $this->assertSame(SyncRow::DIFF_IN_SYNC, $rows[0]->diff);
        $this->assertSame(SyncRow::MATCH_ANCHOR, $rows[0]->match);
        $this->assertFalse($rows[0]->uncertain());
        $this->assertSame([], $rows[0]->allowedDirections(), 'Bei Gleichstand gibt es nichts zu wählen');
    }

    /** Ein im Kalender verschobener Termin fällt auf — und zwar als Abweichung, nicht als Fehlen. */
    public function test_moved_event_shows_up_as_a_time_difference(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $rows = $this->compare($employee, [$log], [$this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00')]);

        $this->assertSame(SyncRow::DIFF_TIME, $rows[0]->diff);
        $this->assertSame(75, $rows[0]->startDeltaMinutes, 'Beginn 75 Minuten später');
        $this->assertSame(30, $rows[0]->endDeltaMinutes);
        $this->assertSame(
            [SyncRow::DIRECTION_LEFT, SyncRow::DIRECTION_RIGHT],
            $rows[0]->allowedDirections(),
            'Beide Richtungen stehen offen',
        );
    }

    /**
     * Sekunden sind keine Abweichung.
     *
     * Beim Einstempeln bekommt der Termin „plus fünf Minuten", beim Ausstempeln
     * wird er nachgezogen — schon dadurch weichen die Werte um Sekunden ab.
     * Würde das zählen, stünde jeder Tag als abweichend in der Liste und die
     * Seite wäre unbrauchbar.
     */
    public function test_differences_within_the_tolerance_do_not_count(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $rows = $this->compare($employee, [$log], [$this->event('ev-1', '2026-06-08 08:00:40', '2026-06-08 16:30:20')]);

        $this->assertSame(SyncRow::DIFF_IN_SYNC, $rows[0]->diff);
    }

    /**
     * Ohne Anker wird geraten — und das muss dranstehen.
     *
     * Eine Vermutung aus „gleicher Tag, Zeiten überschneiden sich" kann den
     * falschen Termin treffen. Als Abweichung darf sie gelten, aber nie
     * unmarkiert.
     */
    public function test_heuristic_match_is_flagged_as_uncertain(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $rows = $this->compare($employee, [$log], [$this->event('ev-x', '2026-06-08 08:30', '2026-06-08 16:00')]);

        $this->assertSame(SyncRow::DIFF_TIME, $rows[0]->diff);
        $this->assertSame(SyncRow::MATCH_HEURISTIC, $rows[0]->match);
        $this->assertTrue($rows[0]->uncertain());
        $this->assertStringContainsString('geraten', $rows[0]->note);
    }

    /**
     * Geraten wird nach der größten Überschneidung, nicht nach der ersten
     * Fundstelle — sonst entschiede die Sortierung, welcher Termin die
     * Stempelung bekommt.
     */
    public function test_heuristic_prefers_the_largest_overlap(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $rows = $this->compare($employee, [$log], [
            $this->event('kurz', '2026-06-08 09:00', '2026-06-08 09:30', 'Besprechung'),
            $this->event('lang', '2026-06-08 08:05', '2026-06-08 16:20'),
        ]);

        $paired = $this->rowFor($rows, (int) $log->id, 'lang');
        $this->assertSame('lang', $paired->event->eventId);

        // Die Besprechung bleibt als Termin ohne Stempelung übrig — und darf
        // nicht zum Löschen angeboten werden.
        $meeting = $this->rowFor($rows, null, 'kurz');
        $this->assertSame(SyncRow::DIFF_ONLY_RIGHT, $meeting->diff);
        $this->assertSame([SyncRow::DIRECTION_LEFT], $meeting->allowedDirections());
    }

    /**
     * Ein Arbeitszeit-Termin schlägt jeden fremden.
     *
     * Sonst bekäme eine Stempelung die Besprechung zugeordnet, nur weil die
     * länger in sie hineinragt als der daneben liegende, womöglich umbenannte
     * Arbeitszeit-Termin — und „nach links übernehmen" setzte die Arbeitszeit
     * auf die Besprechung.
     */
    public function test_heuristic_prefers_a_worktime_event_over_a_foreign_one(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $rows = $this->compare($employee, [$log], [
            // Die Besprechung überschneidet sich länger — trotzdem gewinnt der
            // Arbeitszeit-Termin.
            $this->event('fremd', '2026-06-08 09:00', '2026-06-08 15:00', 'Workshop'),
            $this->event('arbeit', '2026-06-08 08:10', '2026-06-08 09:30'),
        ]);

        $this->assertSame('arbeit', $this->rowFor($rows, (int) $log->id, 'arbeit')->event->eventId);
        $this->assertSame(SyncRow::DIFF_ONLY_RIGHT, $this->rowFor($rows, null, 'fremd')->diff);
    }

    /** Wird doch ein fremder Termin geraten, sagt die Zeile das deutlich. */
    public function test_a_guessed_foreign_event_says_so_plainly(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $rows = $this->compare($employee, [$log], [
            $this->event('fremd', '2026-06-08 10:00', '2026-06-08 11:00', 'Zahnarzt'),
        ]);

        $row = $this->rowFor($rows, (int) $log->id, 'fremd');
        $this->assertTrue($row->uncertain());
        $this->assertStringContainsString('nicht nach Arbeitszeit aus', $row->note);
    }

    /** Zeiten stehen als Ortszeit in der Datenbank, Google antwortet mit Versatz. */
    public function test_event_times_are_compared_in_the_configured_timezone(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        // 06:00Z ist im Sommer 08:00 in Berlin — also gleich, nicht zwei Stunden daneben.
        $event = new CalendarEvent(
            calendarId: 'kal@group.calendar.google.com',
            eventId: 'ev-1',
            summary: 'Arbeitszeit',
            start: CarbonImmutable::parse('2026-06-08T06:00:00Z'),
            end: CarbonImmutable::parse('2026-06-08T14:30:00Z'),
        );

        $rows = $this->compare($employee, [$log], [$event]);

        $this->assertSame(SyncRow::DIFF_IN_SYNC, $rows[0]->diff);
        $this->assertSame(0, $rows[0]->startDeltaMinutes);
    }

    // --- Leere Seiten ------------------------------------------------------

    /**
     * Links eine Stempelung, rechts nichts: der Termin darf nachgetragen werden,
     * die Stempelung aber niemals gelöscht.
     */
    public function test_stamping_without_an_event_never_offers_deleting_the_stamping(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $rows = $this->compare($employee, [$log], []);

        $this->assertSame(SyncRow::DIFF_ONLY_LEFT, $rows[0]->diff);
        $this->assertSame([SyncRow::DIRECTION_RIGHT], $rows[0]->allowedDirections());
        $this->assertFalse($rows[0]->allows(SyncRow::DIRECTION_LEFT));
    }

    /**
     * Ein gelöschter Termin löscht keine Stempelung.
     *
     * Der Kernfall des ganzen Auftrags: wer im Kalender aufräumt, darf damit
     * keinen Arbeitszeitnachweis beseitigen. Angeboten wird links nur das Lösen
     * des toten Verweises.
     */
    public function test_deleted_event_leaves_the_stamping_alone(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-weg');

        $rows = $this->compare($employee, [$log], [], ['ev-weg' => true]);

        $this->assertSame(SyncRow::DIFF_EVENT_DELETED, $rows[0]->diff);
        $this->assertSame(
            [SyncRow::DIRECTION_LEFT, SyncRow::DIRECTION_RIGHT],
            $rows[0]->allowedDirections(),
        );

        $writer = new RecordingCalendarWriter;
        $this->applier($writer)->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_LEFT]);

        $this->assertDatabaseHas('users_logs', [
            'id' => $log->id, 'timein' => '08:00:00', 'timeout' => '16:30:00', 'calendarEventId' => null,
        ]);
        $this->assertSame([], $writer->kinds(), 'Nach links wird nichts in den Kalender geschrieben');
    }

    /**
     * Ein abgesagter Termin ist dasselbe wie ein gelöschter — Google liefert ihn
     * nur noch als Grabstein mit `status = cancelled`.
     */
    public function test_cancelled_event_counts_as_deleted(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-ab');

        $rows = $this->compare($employee, [$log], [
            $this->event('ev-ab', '2026-06-08 08:00', '2026-06-08 16:30', cancelled: true),
        ]);

        $this->assertSame(SyncRow::DIFF_EVENT_DELETED, $rows[0]->diff);
    }

    /**
     * Verschoben ist nicht gelöscht.
     *
     * Taucht ein Verweis im gelesenen Zeitfenster nicht auf, kann der Termin
     * ebenso gut aus dem Fenster heraus verschoben worden sein. Solange das
     * nicht geklärt ist, wird gar nichts angeboten — ein „Termin neu anlegen"
     * würde ihn sonst doppelt in den Kalender setzen.
     */
    public function test_unresolved_reference_offers_nothing_at_all(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-?');

        $rows = $this->compare($employee, [$log], []);

        $this->assertSame(SyncRow::DIFF_EVENT_UNRESOLVED, $rows[0]->diff);
        $this->assertSame([], $rows[0]->allowedDirections());
        $this->assertStringContainsString('verschoben', $rows[0]->note);
    }

    /** Rechts ein Arbeitszeit-Termin, links nichts: beide Richtungen sind denkbar. */
    public function test_worktime_event_without_a_stamping_offers_both_ways(): void
    {
        $employee = $this->makeEmployee();

        $rows = $this->compare($employee, [], [$this->event('ev-allein', '2026-06-08 08:00', '2026-06-08 16:30')]);

        $this->assertSame(SyncRow::DIFF_ONLY_RIGHT, $rows[0]->diff);
        $this->assertSame(
            [SyncRow::DIRECTION_LEFT, SyncRow::DIRECTION_RIGHT],
            $rows[0]->allowedDirections(),
        );
    }

    /** Ein fremder Termin wird nie zum Löschen angeboten. */
    public function test_foreign_event_is_never_offered_for_deletion(): void
    {
        $employee = $this->makeEmployee();

        $rows = $this->compare($employee, [], [
            $this->event('ev-zahnarzt', '2026-06-08 10:00', '2026-06-08 11:00', 'Zahnarzt'),
        ]);

        $this->assertSame([SyncRow::DIRECTION_LEFT], $rows[0]->allowedDirections());

        $writer = new RecordingCalendarWriter;
        $result = $this->applier($writer)->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_RIGHT]);

        $this->assertSame([], $writer->kinds(), 'Fremder Termin bleibt unangetastet');
        $this->assertFalse($result['results'][0]['ok']);
    }

    /** Eine offene Stempelung hat kein Ende — das darf keine Abweichung sein. */
    public function test_open_stamping_compares_only_the_start(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', null, 'ev-offen');

        $rows = $this->compare($employee, [$log], [$this->event('ev-offen', '2026-06-08 08:00', '2026-06-08 08:05')]);

        $this->assertSame(SyncRow::DIFF_IN_SYNC, $rows[0]->diff);
        $this->assertTrue($rows[0]->logOpen);
        $this->assertNull($rows[0]->endDeltaMinutes);
        $this->assertStringContainsString('ausgestempelt', $rows[0]->note);
    }

    /** Ein ganztägiger Termin trägt keine Uhrzeit und taugt nicht zum Zeitvergleich. */
    public function test_all_day_event_is_not_treated_as_a_time_difference(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-ganz');

        $rows = $this->compare($employee, [$log], [
            $this->event('ev-ganz', '2026-06-08 00:00', '2026-06-09 00:00', 'Betriebsausflug', allDay: true),
        ]);

        $this->assertSame(SyncRow::DIFF_IN_SYNC, $rows[0]->diff);
        $this->assertSame([], $rows[0]->allowedDirections());
        $this->assertStringContainsString('Ganztägig', $rows[0]->note);
    }

    /** Eine Schicht über Mitternacht endet am Folgetag, nicht vor ihrem Beginn. */
    public function test_overnight_shift_ends_on_the_next_day(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '22:00:00', '06:00:00', 'ev-nacht');

        $rows = $this->compare($employee, [$log], [$this->event('ev-nacht', '2026-06-08 22:00', '2026-06-09 06:00')]);

        $this->assertSame(SyncRow::DIFF_IN_SYNC, $rows[0]->diff);
        $this->assertSame('2026-06-09 06:00', $rows[0]->logEnd->format('Y-m-d H:i'));
    }

    // --- Richtung: Kalender → Zeiterfassung --------------------------------

    /**
     * Nach links übernehmen ändert einen Nachweis — und muss deshalb im
     * bestehenden Änderungsprotokoll stehen, mit erkennbarem Grund.
     */
    public function test_adopting_from_the_calendar_is_recorded_with_a_reason(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $rows = $this->compare($employee, [$log], [$this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00')]);
        $this->applier()->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_LEFT]);

        $this->assertDatabaseHas('users_logs', [
            'id' => $log->id, 'timein' => '09:15:00', 'timeout' => '17:00:00', 'card_out' => 1,
        ]);

        $change = UserLogChange::where('user_log_id', $log->id)->latest('id')->first();
        $this->assertNotNull($change, 'Die Änderung muss protokolliert sein');
        $this->assertSame(UserLogChange::CHANNEL_CALENDAR, $change->channel);
        $this->assertStringContainsString('Google Kalender', $change->reason);
        $this->assertStringContainsString('ev-1', $change->reason, 'Der Termin gehört in den Grund');
        $this->assertSame('08:00:00', $change->before['timein']);
        $this->assertSame('09:15:00', $change->after['timein']);
    }

    /** Bei geratener Zuordnung steht die Unsicherheit mit im Grund. */
    public function test_reason_records_that_the_match_was_only_guessed(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $rows = $this->compare($employee, [$log], [$this->event('ev-y', '2026-06-08 09:00', '2026-06-08 17:00')]);
        $this->applier()->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_LEFT]);

        $change = UserLogChange::where('user_log_id', $log->id)->latest('id')->first();
        $this->assertStringContainsString('unsicher', $change->reason);
    }

    /**
     * Aus einem Termin eine Stempelung zu machen ist der heikelste Schritt: sie
     * muss als aus dem Kalender stammend erkennbar bleiben und darf nicht als
     * Karten-Stempelung durchgehen.
     */
    public function test_a_stamping_created_from_an_event_is_marked_as_such(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);

        $rows = $this->compare($employee, [], [$this->event('ev-neu', '2026-06-08 08:00', '2026-06-08 16:30')]);
        $result = $this->applier()->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_LEFT]);

        $this->assertTrue($result['results'][0]['ok'], $result['results'][0]['message']);

        $log = UserLog::where('employee_id', $employee->id)->first();
        $this->assertNotNull($log);
        $this->assertSame(UserLog::SOURCE_CALENDAR, $log->source);
        $this->assertNotSame(UserLog::SOURCE_CARD, $log->source);
        $this->assertSame('ev-neu', $log->calendarEventId);
        $this->assertSame('08:00:00', $log->timein);

        $change = UserLogChange::where('user_log_id', $log->id)->first();
        $this->assertSame(UserLogChange::ACTION_CREATED, $change->action);
        $this->assertSame(UserLogChange::CHANNEL_CALENDAR, $change->channel);
        $this->assertStringContainsString('ev-neu', $change->reason);
    }

    /** Ohne ausdrückliche Wahl entsteht aus einem Termin keine Stempelung. */
    public function test_no_stamping_is_invented_without_a_decision(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);

        $rows = $this->compare($employee, [], [$this->event('ev-neu', '2026-06-08 08:00', '2026-06-08 16:30')]);
        $this->applier()->apply($rows, []);

        $this->assertDatabaseCount('users_logs', 0);
    }

    /** Eine Stempelung über die Namensliste bleibt eine Namenslisten-Stempelung. */
    public function test_adopting_times_keeps_the_original_source(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1', UserLog::SOURCE_KIOSK);

        $rows = $this->compare($employee, [$log], [$this->event('ev-1', '2026-06-08 09:00', '2026-06-08 17:00')]);
        $this->applier()->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_LEFT]);

        $this->assertSame(UserLog::SOURCE_KIOSK, $log->fresh()->source);
    }

    /**
     * Ein Termin ohne Ende übernimmt nichts in eine abgeschlossene Stempelung.
     *
     * Nur den Beginn zu setzen hieße, eine Gehen-Zeit stehen zu lassen, die
     * davor liegt — ein Nachweis, der sich selbst widerspricht.
     */
    public function test_an_event_without_an_end_does_not_half_overwrite_a_closed_stamping(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $rows = $this->compare($employee, [$log], [$this->event('ev-1', '2026-06-08 17:00', null)]);
        $result = $this->applier()->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_LEFT]);

        $this->assertFalse($result['results'][0]['ok']);
        $this->assertDatabaseHas('users_logs', [
            'id' => $log->id, 'timein' => '08:00:00', 'timeout' => '16:30:00',
        ]);
    }

    // --- Richtung: Zeiterfassung → Kalender --------------------------------

    /** Fehlt der Termin, wird er angelegt — und die Stempelung merkt sich seine ID. */
    public function test_pushing_to_the_calendar_creates_the_missing_event(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $rows = $this->compare($employee, [$log], []);
        $writer = new RecordingCalendarWriter;
        $result = $this->applier($writer)->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_RIGHT]);

        $this->assertTrue($result['results'][0]['ok'], $result['results'][0]['message']);
        $this->assertSame(['create'], $writer->kinds());
        $this->assertSame('2026-06-08 08:00:00', $writer->calls[0][3]);
        $this->assertSame('2026-06-08 16:30:00', $writer->calls[0][4]);
        $this->assertSame('neu-1', $log->fresh()->calendarEventId);
    }

    /** Weichen die Zeiten ab, wird der vorhandene Termin nachgezogen. */
    public function test_pushing_to_the_calendar_updates_a_diverged_event(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $rows = $this->compare($employee, [$log], [$this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00')]);
        $writer = new RecordingCalendarWriter;
        $this->applier($writer)->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_RIGHT]);

        $this->assertSame(['update'], $writer->kinds());
        $this->assertSame('ev-1', $writer->calls[0][2]);
        $this->assertSame('2026-06-08 08:00:00', $writer->calls[0][3], 'Der Kalender folgt der Stempelung');
        $this->assertSame('08:00:00', $log->fresh()->timein, 'Die Stempelung bleibt unangetastet');
    }

    /**
     * Wird eine geratene Zuordnung nach rechts bestätigt, wird sie fest: die
     * Stempelung bekommt den Anker, damit beim nächsten Lauf nichts mehr geraten
     * werden muss.
     */
    public function test_confirming_a_guess_writes_the_anchor(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $rows = $this->compare($employee, [$log], [$this->event('ev-geraten', '2026-06-08 09:00', '2026-06-08 17:00')]);
        $this->applier(new RecordingCalendarWriter)->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_RIGHT]);

        $this->assertSame('ev-geraten', $log->fresh()->calendarEventId);

        $change = UserLogChange::where('user_log_id', $log->id)->latest('id')->first();
        $this->assertSame(UserLogChange::CHANNEL_CALENDAR, $change->channel);
        $this->assertStringContainsString('ev-geraten', $change->reason);
    }

    /** Einen eigenen Arbeitszeit-Termin ohne Stempelung darf man löschen. */
    public function test_pushing_to_the_calendar_deletes_an_orphaned_worktime_event(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);

        $rows = $this->compare($employee, [], [$this->event('ev-waise', '2026-06-08 08:00', '2026-06-08 16:30')]);
        $writer = new RecordingCalendarWriter;
        $this->applier($writer)->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_RIGHT]);

        $this->assertSame(['delete'], $writer->kinds());
        $this->assertSame('ev-waise', $writer->calls[0][2]);
        // Löschen nach rechts legt links nichts an.
        $this->assertDatabaseCount('users_logs', 0);
    }

    /** Eine Richtung, die die Zeile nicht zulässt, wird abgelehnt statt ausgeführt. */
    public function test_a_direction_the_row_forbids_is_refused(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $rows = $this->compare($employee, [$log], []);
        $result = $this->applier()->apply($rows, [$rows[0]->key => SyncRow::DIRECTION_LEFT]);

        $this->assertFalse($result['results'][0]['ok']);
        $this->assertStringContainsString('nicht zulässig', $result['results'][0]['message']);
        $this->assertDatabaseHas('users_logs', ['id' => $log->id, 'timein' => '08:00:00']);
    }

    // --- Zeitbudget ---------------------------------------------------------

    /**
     * Mit erschöpftem Budget bleibt der Rest stehen — und wird beim nächsten
     * Aufruf nachgeholt, ohne das Erledigte ein zweites Mal anzufassen.
     */
    public function test_applying_respects_the_time_budget_and_resumes(): void
    {
        $employee = $this->makeEmployee();
        $this->actingAs($employee);
        $logs = [
            $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00'),
            $this->makeLog($employee, '2026-06-09', '08:00:00', '16:30:00'),
            $this->makeLog($employee, '2026-06-10', '08:00:00', '16:30:00'),
        ];

        $rows = $this->compare($employee, $logs, []);
        $decisions = [];
        foreach ($rows as $row) {
            $decisions[$row->key] = SyncRow::DIRECTION_RIGHT;
        }

        $writer = new RecordingCalendarWriter;
        $applier = $this->applier($writer);

        // Budget 0 erzwingt den kleinstmöglichen Schritt: eine Zeile je Aufruf.
        $applied = [];
        $calls = 0;
        do {
            $result = $applier->apply($rows, $decisions, $applied, budgetSeconds: 0.0);
            $applied = $result['applied'];
            $calls++;
            $this->assertLessThan(10, $calls, 'Fortsetzen kommt nicht voran');
        } while (! $result['done']);

        $this->assertSame(3, $calls, 'je Aufruf genau eine Zeile');
        $this->assertSame(['create', 'create', 'create'], $writer->kinds());
        $this->assertCount(3, array_filter($applied), 'jede Zeile genau einmal');

        // Gegenprobe: ein weiterer Aufruf darf nichts mehr tun.
        $again = $applier->apply($rows, $decisions, $applied, budgetSeconds: 999.0);
        $this->assertSame([], $again['results']);
        $this->assertSame(['create', 'create', 'create'], $writer->kinds());
    }

    /** Dasselbe beim Laden: wer nicht drankam, steht in `next`. */
    public function test_loading_respects_the_time_budget_and_resumes(): void
    {
        $a = $this->makeEmployee('a@example.de');
        $b = $this->makeEmployee('b@example.de');
        $this->makeLog($a, '2026-06-08', '08:00:00', '16:30:00');
        $this->makeLog($b, '2026-06-08', '09:00:00', '17:00:00');

        $loader = new CalendarSyncLoader(new ArrayCalendarEventSource, new CalendarComparer, self::TZ);

        $rows = [];
        $next = 0;
        $calls = 0;
        do {
            $result = $loader->load([$a, $b], Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'),
                budgetSeconds: 0.0, resumeAt: $next);
            $rows = [...$rows, ...$result['rows']];
            $next = $result['next'];
            $calls++;
            $this->assertLessThan(10, $calls, 'Fortsetzen kommt nicht voran');
        } while (! $result['done']);

        $this->assertSame(2, $calls, 'je Aufruf genau ein Mitarbeiter');
        $this->assertSame(2, $result['units_total']);
        $this->assertCount(2, $rows, 'jede Stempelung genau einmal');

        // Gegenprobe: in einem Rutsch dasselbe.
        $oneGo = $loader->load([$a, $b], Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'),
            budgetSeconds: 999.0);
        $this->assertTrue($oneGo['done']);
        $this->assertSame(
            array_map(fn (SyncRow $r) => $r->key, $rows),
            array_map(fn (SyncRow $r) => $r->key, $oneGo['rows']),
        );
    }

    // --- Laden --------------------------------------------------------------

    /**
     * Ein Kalender, der nicht antwortet, darf nicht als „keine Termine"
     * durchgehen: sonst stünde jede Stempelung als eine ohne Termin da und ließe
     * sich zum Anlegen anbieten — Doppelungen im Kalender wären die Folge.
     */
    public function test_an_unreadable_calendar_is_reported_not_treated_as_empty(): void
    {
        $employee = $this->makeEmployee();
        $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $loader = new CalendarSyncLoader(new class implements CalendarEventSource
        {
            public function eventsBetween(string $calendarId, \Carbon\CarbonInterface $from, \Carbon\CarbonInterface $to): array
            {
                throw new \RuntimeException('Kalender antwortet nicht');
            }

            public function eventWasDeleted(string $calendarId, string $eventId): ?bool
            {
                return null;
            }
        }, new CalendarComparer, self::TZ);

        $result = $loader->load([$employee], Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));

        $this->assertSame([], $result['rows']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('antwortet nicht', $result['errors'][0]);
    }

    /** Ohne hinterlegten Kalender gibt es nichts zu vergleichen — und keinen Lärm. */
    public function test_employee_without_a_calendar_produces_no_rows(): void
    {
        $employee = $this->makeEmployee('ohne@example.de', calendar: null);
        $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $loader = new CalendarSyncLoader(new ArrayCalendarEventSource, new CalendarComparer, self::TZ);
        $result = $loader->load([$employee], Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));

        $this->assertSame([], $result['rows']);
        $this->assertSame(1, $result['without_calendar']);
    }

    /** Gelesen werden alle Kalender des Mitarbeiters — der seiner Karten und sein eigener. */
    public function test_all_calendars_of_an_employee_are_read(): void
    {
        $employee = $this->makeEmployee();
        Cardholder::create([
            'username' => 'Kalli', 'card_uid' => 'CAFE01', 'employee_id' => $employee->id,
            'calendarId' => 'karte@group.calendar.google.com', 'add_card' => 1, 'device_dep' => 'All',
            'serialnumber' => 1, 'device_uid' => 'a1b2c3d4e5f60718', 'user_date' => '2026-01-01',
        ]);

        $this->assertSame(
            ['karte@group.calendar.google.com', 'kal@group.calendar.google.com'],
            CalendarSyncLoader::calendarsFor($employee->fresh()),
        );
    }

    // --- Zustand zwischen Anzeigen und Übernehmen ---------------------------

    /**
     * Zwischen Vergleich und Klick liegt ein Seitenaufruf. Hat jemand die
     * Stempelung in der Zwischenzeit geändert, wird die Entscheidung verworfen
     * statt über die fremde Änderung zu schreiben.
     */
    public function test_a_stamping_changed_since_the_comparison_is_not_overwritten(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $rows = $this->compare($employee, [$log], [$this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00')]);
        $state = $rows[0]->toState();

        $this->assertNotNull(SyncRow::fromState($state, self::TZ), 'Unverändert lässt sie sich zurückholen');

        UserLog::withoutEvents(fn () => $log->update(['timein' => '07:45:00']));

        $this->assertNull(SyncRow::fromState($state, self::TZ), 'Nach fremder Änderung nicht mehr');
    }

    /** Eine gelöschte Stempelung lässt sich nicht mehr übernehmen. */
    public function test_a_deleted_stamping_cannot_be_applied(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $state = $this->compare($employee, [$log], [
            $this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00'),
        ])[0]->toState();

        UserLog::withoutEvents(fn () => $log->delete());

        $this->assertNull(SyncRow::fromState($state, self::TZ));
    }

    /**
     * Der Zeilenschlüssel darf keinen Punkt enthalten.
     *
     * Die Richtungsauswahl hängt über `wire:model="decisions.<Schlüssel>"` daran.
     * Ein Punkt — und Kalender-IDs wie `name@group.calendar.google.com` bringen
     * reichlich davon mit — würde den Pfad verschachteln, und die Auswahl käme
     * nie am Server an. Das fällt im Browser auf, nicht in der Logik, also
     * gehört es hierher.
     */
    public function test_row_keys_are_usable_as_a_form_path(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $rows = $this->compare($employee, [$log], [
            $this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00'),
            $this->event('ev-2', '2026-06-09 08:00', '2026-06-09 16:00'),
        ]);

        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $row->key, $row->key);
        }
        $this->assertCount(count($rows), array_unique(array_map(fn (SyncRow $r) => $r->key, $rows)));
    }

    /**
     * Wird nach einem Teillauf der Zeitraum geändert, fängt der Vergleich von
     * vorn an.
     *
     * Sonst machte „Fortsetzen" mitten in der Mitarbeiterliste eines anderen
     * Laufs weiter und vermischte beide Stände — am Ende stünden Zeilen aus zwei
     * Zeiträumen untereinander.
     */
    public function test_changing_the_range_restarts_the_comparison(): void
    {
        $employee = $this->makeEmployee('weiter@example.de', role: Employee::ROLE_HR);
        $this->actingAs($employee);
        $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');
        $this->makeLog($employee, '2026-07-08', '08:00:00', '16:30:00', 'ev-2');

        $this->app->bind(CalendarEventSource::class, fn () => new ArrayCalendarEventSource([
            $this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00'),
            $this->event('ev-2', '2026-07-08 09:15', '2026-07-08 17:00'),
        ]));
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));

        $page = \Livewire\Livewire::test(\App\Filament\Pages\CalendarSyncPage::class)
            ->set('data.employee_id', $employee->id)
            ->set('data.from', '2026-06-01')
            ->set('data.to', '2026-06-30')
            ->call('compare');

        $this->assertCount(1, $page->get('rows'));

        // Anderer Monat: die alte Zeile darf nicht stehen bleiben.
        $page->set('data.from', '2026-07-01')->set('data.to', '2026-07-31')->call('compare');

        $rows = $page->get('rows');
        $this->assertCount(1, $rows);
        $this->assertSame('ev-2', $rows[0]['event']['event_id']);
    }

    /** Die erlaubten Richtungen reisen im Wertesatz mit, statt je Zeile neu erhoben zu werden. */
    public function test_allowed_directions_travel_with_the_row_state(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00');

        $state = $this->compare($employee, [$log], [])[0]->toState();

        $this->assertSame([SyncRow::DIRECTION_RIGHT], $state['allowed']);
    }

    /** Der Wertesatz übersteht Hin- und Rückweg unverändert. */
    public function test_row_state_survives_the_round_trip(): void
    {
        $employee = $this->makeEmployee();
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $row = $this->compare($employee, [$log], [$this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00')])[0];
        $back = SyncRow::fromState($row->toState(), self::TZ);

        $this->assertSame($row->key, $back->key);
        $this->assertSame($row->diff, $back->diff);
        $this->assertSame($row->match, $back->match);
        $this->assertSame($row->startDeltaMinutes, $back->startDeltaMinutes);
        $this->assertSame($row->event->eventId, $back->event->eventId);
        $this->assertSame(
            $row->event->start->format('Y-m-d H:i'),
            $back->event->start->format('Y-m-d H:i'),
        );
    }

    // --- Die Seite im Panel --------------------------------------------------

    /** Nur Personal und Administration kommen an den Abgleich. */
    public function test_the_page_is_manager_only(): void
    {
        $this->seed();
        $admin = Employee::where('email', 'admin@example.de')->first();
        $employee = Employee::where('email', 'max@example.de')->first();

        $this->actingAs($admin)->get('/admin/calendar-sync-page')->assertSuccessful();
        $this->flushSession();
        $this->actingAs($employee)->get('/admin/calendar-sync-page')->assertForbidden();
    }

    /** Der ganze Weg durch die Seite: vergleichen, wählen, übernehmen — ohne Netz. */
    public function test_the_page_compares_and_applies_what_was_chosen(): void
    {
        // Die Seite ist Personal/Administration vorbehalten.
        $employee = $this->makeEmployee('seite@example.de', role: Employee::ROLE_HR);
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $this->app->bind(CalendarEventSource::class, fn () => new ArrayCalendarEventSource([
            $this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00'),
        ]));
        $writer = new RecordingCalendarWriter;
        $this->app->bind(CalendarWriter::class, fn () => $writer);

        // Filament-Seiten sind Livewire-Komponenten und wollen wissen, in
        // welchem Panel sie laufen; über HTTP setzt das die Middleware.
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));

        $page = \Livewire\Livewire::test(\App\Filament\Pages\CalendarSyncPage::class)
            ->set('data.employee_id', $employee->id)
            ->set('data.from', '2026-06-01')
            ->set('data.to', '2026-06-30')
            ->call('compare');

        $rows = $page->get('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(SyncRow::DIFF_TIME, $rows[0]['diff']);

        $page->set('decisions.'.$rows[0]['key'], SyncRow::DIRECTION_LEFT)
            ->call('applySelected');

        $this->assertSame('09:15:00', $log->fresh()->timein);
        $this->assertSame([], $writer->kinds(), 'Nach links wird im Kalender nichts geändert');
    }

    /** Ohne Entscheidung passiert auf der Seite nichts. */
    public function test_the_page_writes_nothing_without_a_decision(): void
    {
        $employee = $this->makeEmployee('still@example.de', role: Employee::ROLE_HR);
        $this->actingAs($employee);
        $log = $this->makeLog($employee, '2026-06-08', '08:00:00', '16:30:00', 'ev-1');

        $this->app->bind(CalendarEventSource::class, fn () => new ArrayCalendarEventSource([
            $this->event('ev-1', '2026-06-08 09:15', '2026-06-08 17:00'),
        ]));
        $writer = new RecordingCalendarWriter;
        $this->app->bind(CalendarWriter::class, fn () => $writer);

        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));

        \Livewire\Livewire::test(\App\Filament\Pages\CalendarSyncPage::class)
            ->set('data.employee_id', $employee->id)
            ->set('data.from', '2026-06-01')
            ->set('data.to', '2026-06-30')
            ->call('compare')
            ->call('applySelected');

        $this->assertSame('08:00:00', $log->fresh()->timein);
        $this->assertSame([], $writer->kinds());
        $this->assertDatabaseCount('user_log_changes', 0);
    }

    private function applier(?RecordingCalendarWriter $writer = null): CalendarSyncApplier
    {
        return new CalendarSyncApplier(
            $writer ?? new RecordingCalendarWriter,
            app(WorktimeService::class),
            self::TZ,
        );
    }
}
