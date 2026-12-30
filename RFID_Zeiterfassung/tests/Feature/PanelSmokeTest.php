<?php

namespace Tests\Feature;

use App\Models\Absence;
use App\Models\Contract;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\UserLog;
use App\Services\BalanceFormat;
use App\Services\WorktimeReport;
use App\Services\WorktimeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\Passport;
use Tests\TestCase;

class PanelSmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The holiday lookup caches statically; reset it so DB rollbacks between
        // tests can't leak holidays into an unrelated test.
        \App\Models\Holiday::flushCache();
        // Same for the memoized balance format and the settings cache.
        \App\Services\BalanceFormat::forget();
        \App\Models\Setting::flushCache();
    }

    private function makeEmployee(string $role = Employee::ROLE_EMPLOYEE, string $email = 'e@example.de'): Employee
    {
        return Employee::create([
            'name' => 'Test '.$role,
            'email' => $email,
            'password' => Hash::make('secret123'),
            'role' => $role,
            'is_active' => true,
        ]);
    }

    public function test_admin_sees_all_pages_employee_is_restricted(): void
    {
        $this->seed();
        $admin = Employee::where('email', 'admin@example.de')->first();
        $employee = Employee::where('email', 'max@example.de')->first();

        $everyone = ['/admin', '/admin/absences', '/admin/work-days', '/admin/check-in-out', '/admin/worktime-report-page'];
        $managerOnly = ['/admin/employees', '/admin/devices', '/admin/cardholders', '/admin/user-logs', '/admin/user-logs/create', '/admin/holidays', '/admin/manage-settings', '/admin/enroll-card', '/admin/calendar-sync-page'];

        // Admin reaches everything.
        foreach ([...$everyone, ...$managerOnly] as $url) {
            $this->actingAs($admin)->get($url)->assertSuccessful();
        }

        // Switch user: flush the session so AuthenticateSession does not log us
        // out on the password-hash mismatch from the previous user.
        $this->flushSession();

        foreach ($everyone as $url) {
            $this->actingAs($employee)->get($url)->assertSuccessful();
        }
        foreach ($managerOnly as $url) {
            $this->actingAs($employee)->get($url)->assertForbidden();
        }
    }

    /** The token may travel in the Authorization header instead of the URL. */
    public function test_device_api_accepts_a_bearer_token(): void
    {
        $this->seed();

        $this->withHeader('Authorization', 'Bearer a1b2c3d4e5f60718')
            ->get('/getdata.php?card_uid=deadbeef')
            ->assertStatus(200)
            ->assertSee('Max Mustermann');
    }

    /**
     * Which way is allowed is the operator's choice: switching to header-only
     * locks out firmware that still puts the token in the URL, which is the
     * point — but it must not happen by accident.
     *
     * @dataProvider deviceAuthModeCases
     */
    public function test_device_auth_mode_decides_which_way_is_accepted(
        string $mode, bool $queryWorks, bool $bearerWorks
    ): void {
        $this->seed();
        Setting::put('device_auth_mode', $mode);

        $viaQuery = $this->get('/getdata.php?device_token=a1b2c3d4e5f60718&card_uid=deadbeef');
        $this->assertSame($queryWorks ? 200 : 503, $viaQuery->getStatusCode(), "Adresszeile bei {$mode}");

        $viaHeader = $this->withHeader('Authorization', 'Bearer a1b2c3d4e5f60718')
            ->get('/getdata.php?card_uid=beefcafe');
        $this->assertSame($bearerWorks ? 200 : 503, $viaHeader->getStatusCode(), "Header bei {$mode}");
    }

    public static function deviceAuthModeCases(): array
    {
        return [
            'beides erlaubt' => [Device::AUTH_BOTH, true, true],
            'nur Header' => [Device::AUTH_BEARER, false, true],
            'nur Adresszeile' => [Device::AUTH_QUERY, true, false],
            'kaputter Wert faellt auf beides zurueck' => ['bogus', true, true],
        ];
    }

    /** The reader fetches what the panel decides: mode, time zone as POSIX rule, intervals. */
    public function test_device_fetches_its_configuration(): void
    {
        $this->seed();
        Setting::put('timezone', 'Europe/Berlin');

        $this->withHeader('Authorization', 'Bearer a1b2c3d4e5f60718')
            ->getJson('/api/v1/device/config')
            ->assertStatus(200)
            ->assertJsonPath('tz', 'CET-1CEST,M3.5.0,M10.5.0/3')
            ->assertJsonPath('timezone', 'Europe/Berlin')
            ->assertJsonStructure(['name', 'mode', 'ntp_server', 'server_time', 'intervals' => ['status', 'config', 'flush']]);

        $this->flushHeaders()->getJson('/api/v1/device/config')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer 0123456789abcdef')
            ->getJson('/api/v1/device/config')->assertStatus(401);
    }

    /** What a reader reports about itself lands on the device, the LAN address included. */
    public function test_device_reports_its_status(): void
    {
        $this->seed();

        $this->withHeader('Authorization', 'Bearer a1b2c3d4e5f60718')
            ->postJson('/api/v1/device/status', [
                'firmware' => '2.5', 'pending' => 3, 'ip' => '192.168.16.82',
                'uptime' => 3600, 'rssi' => -61, 'ssid' => 'Buero', 'free_heap' => 180000,
                'reader' => 'PN532 v1.6', 'reset_reason' => 'poweron', 'bogus' => 'weg damit',
            ])
            ->assertStatus(200)->assertJsonStructure(['server_time']);

        $device = Device::where('device_uid', 'a1b2c3d4e5f60718')->first();
        $this->assertSame('2.5', $device->firmware_version);
        $this->assertSame(3, (int) $device->pending_count);
        $this->assertSame('192.168.16.82', $device->local_ip);
        $this->assertSame(-61, $device->status_report['rssi']);
        $this->assertSame('PN532 v1.6', $device->status_report['reader']);
        $this->assertArrayNotHasKey('bogus', $device->status_report);
        $this->assertNotNull($device->last_seen_at);

        $this->withHeader('Authorization', 'Bearer a1b2c3d4e5f60718')
            ->postJson('/api/v1/device/status', ['rssi' => 20])->assertStatus(422);
    }

    /** Stamping and backfilling under the device prefix, same as the old path. */
    public function test_device_stampings_live_under_the_device_prefix(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-01 09:00:00'));

        $this->withHeader('Authorization', 'Bearer a1b2c3d4e5f60718')
            ->postJson('/api/v1/device/stampings', ['events' => [
                ['uid' => 'dev-1', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T07:03:12+02:00'],
            ]])
            ->assertStatus(200)->assertJsonPath('results.0.status', 'checkin')
            ->assertJsonPath('results.0.time', '07:03');
    }

    /** A malformed bearer token is rejected like a malformed query one. */
    public function test_device_api_rejects_a_malformed_bearer_token(): void
    {
        $this->seed();

        $this->withHeader('Authorization', 'Bearer not-hex')
            ->get('/getdata.php?card_uid=deadbeef')
            ->assertStatus(503)->assertSee('Error: Ungueltige Anfrage');
    }

    private function postStampings(array $events, string $token = 'a1b2c3d4e5f60718', array $extra = [])
    {
        return $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/stampings', $extra + ['events' => $events]);
    }

    /** A buffered stamping books with the time it happened, not the upload time. */
    public function test_buffered_stamping_uses_the_device_time(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-01 09:00:00'));

        $r = $this->postStampings([
            ['uid' => 'dev-1', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T07:03:12+02:00'],
        ]);

        $r->assertStatus(200)->assertJsonPath('results.0.status', 'checkin')
            ->assertJsonPath('results.0.name', 'Max Mustermann')
            ->assertJsonPath('results.0.duplicate', false);

        $log = \App\Models\UserLog::where('card_uid', 'deadbeef')->latest('id')->first();
        $this->assertSame('07:03:12', substr((string) $log->timein, 0, 8), 'die Zeit vom Gerät, nicht 09:00');
    }

    /** The reader shows the booked time and where the day stands — net, against the target. */
    public function test_stamping_answer_carries_time_and_worked_minutes_of_the_day(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-01 18:00:00'));

        $r = $this->postStampings([
            ['uid' => 'dev-1', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T07:00:00+02:00'],
            ['uid' => 'dev-2', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T16:30:00+02:00'],
        ]);

        $log = \App\Models\UserLog::where('card_uid', 'deadbeef')->latest('id')->first();
        $worktime = app(\App\Services\WorktimeService::class);
        $day = Carbon::parse('2026-10-01');

        $r->assertStatus(200)
            ->assertJsonPath('results.0.time', '07:00')
            ->assertJsonPath('results.1.status', 'checkout')
            ->assertJsonPath('results.1.time', '16:30')
            ->assertJsonPath('results.1.worked_minutes', $worktime->workedMinutes($log->employee, $day))
            ->assertJsonPath('results.1.expected_minutes', $worktime->expectedMinutes($log->employee, $day));
        $this->assertGreaterThan(0, $r->json('results.1.worked_minutes'));

        // Nochmals geliefert: dieselbe Auskunft, nichts doppelt gebucht.
        $this->postStampings([['uid' => 'dev-2', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T16:30:00+02:00']])
            ->assertJsonPath('results.0.duplicate', true)
            ->assertJsonPath('results.0.time', '16:30');

        // Eine abgelehnte Karte bekommt keine Tageswerte.
        $this->postStampings([['uid' => 'dev-3', 'card_uid' => '0badc0de', 'at' => '2026-10-01T16:31:00+02:00']])
            ->assertJsonMissingPath('results.0.worked_minutes');
    }

    /** Several at once, in order — a reader empties its buffer in one go. */
    public function test_several_buffered_stampings_are_booked_in_order(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-01 18:00:00'));

        $r = $this->postStampings([
            ['uid' => 'dev-1', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T07:00:00+02:00'],
            ['uid' => 'dev-2', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T16:30:00+02:00'],
        ]);

        $r->assertStatus(200)
            ->assertJsonPath('results.0.status', 'checkin')
            ->assertJsonPath('results.1.status', 'checkout');

        $log = \App\Models\UserLog::where('card_uid', 'deadbeef')->latest('id')->first();
        $this->assertSame('07:00:00', substr((string) $log->timein, 0, 8));
        $this->assertSame('16:30:00', substr((string) $log->timeout, 0, 8));
    }

    /**
     * The answer can get lost on the way back, so the device retries. That must
     * not book the same tap twice.
     */
    public function test_redelivering_an_event_books_nothing_twice(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-01 09:00:00'));
        $event = ['uid' => 'dev-1', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T07:03:12+02:00'];

        $this->postStampings([$event])->assertJsonPath('results.0.duplicate', false);
        $again = $this->postStampings([$event]);

        $again->assertStatus(200)
            ->assertJsonPath('results.0.status', 'checkin')
            ->assertJsonPath('results.0.duplicate', true);

        $this->assertSame(1, \App\Models\UserLog::where('card_uid', 'deadbeef')->count());
        $this->assertSame(1, \App\Models\DeviceEvent::count());
    }

    /** The same uid from another reader is a different event. */
    public function test_event_uids_are_only_unique_per_device(): void
    {
        $this->seed();
        $second = \App\Models\Device::create([
            'device_name' => 'Tor 2', 'device_dep' => 'All',
            'device_uid' => '00112233445566aa', 'device_date' => '2026-01-01',
            'device_mode' => \App\Models\Device::MODE_TIME,
        ]);

        $event = ['uid' => 'counter-1', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T07:00:00+02:00'];
        $this->postStampings([$event])->assertJsonPath('results.0.duplicate', false);
        $this->postStampings([$event], $second->device_uid)->assertJsonPath('results.0.duplicate', false);

        $this->assertSame(2, \App\Models\DeviceEvent::count());
    }

    /** A clock running far ahead would book work that has not happened yet. */
    public function test_a_device_clock_in_the_future_falls_back_to_server_time(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-01 09:00:00'));

        $this->postStampings([
            ['uid' => 'dev-1', 'card_uid' => 'deadbeef', 'at' => '2027-01-01T07:00:00+01:00'],
        ])->assertJsonPath('results.0.status', 'checkin');

        $log = \App\Models\UserLog::where('card_uid', 'deadbeef')->latest('id')->first();
        $this->assertSame('2026-10-01', substr((string) $log->checkindate, 0, 10));
    }

    /** A reader without a clock may omit the time; the server fills it in. */
    public function test_stamping_without_a_time_falls_back_to_server_time(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-01 09:15:00'));

        $this->postStampings([['uid' => 'dev-1', 'card_uid' => 'deadbeef', 'at' => null]])
            ->assertStatus(200)->assertJsonPath('results.0.status', 'checkin');

        $log = \App\Models\UserLog::where('card_uid', 'deadbeef')->latest('id')->first();
        $this->assertSame('09:15:00', substr((string) $log->timein, 0, 8));
    }

    /** Reader state is recorded so a silent one can be spotted. */
    public function test_upload_records_reader_state(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-01 09:00:00'));

        $this->postStampings(
            [['uid' => 'dev-1', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T07:00:00+02:00']],
            extra: ['firmware' => '2.4', 'pending' => 7],
        )->assertStatus(200);

        $device = \App\Models\Device::where('device_uid', 'a1b2c3d4e5f60718')->first();
        $this->assertSame('2.4', $device->firmware_version);
        $this->assertSame(7, $device->pending_count);
        $this->assertNotNull($device->last_seen_at);
    }

    /** @dataProvider badStampingRequests */
    public function test_bad_upload_is_refused(array $headers, array $body, int $status): void
    {
        $this->seed();

        $this->withHeaders($headers)->postJson('/api/v1/stampings', $body)->assertStatus($status);
    }

    public static function badStampingRequests(): array
    {
        $good = ['uid' => 'x', 'card_uid' => 'deadbeef', 'at' => '2026-10-01T07:00:00+02:00'];

        return [
            'ohne Token' => [[], ['events' => [$good]], 401],
            'unbekanntes Gerät' => [['Authorization' => 'Bearer ffffffffffffffff'], ['events' => [$good]], 401],
            'Token kein Hex' => [['Authorization' => 'Bearer nope'], ['events' => [$good]], 401],
            'keine Ereignisse' => [['Authorization' => 'Bearer a1b2c3d4e5f60718'], ['events' => []], 422],
            'Karte kein Hex' => [['Authorization' => 'Bearer a1b2c3d4e5f60718'],
                ['events' => [['uid' => 'x', 'card_uid' => 'zz', 'at' => '2026-10-01T07:00:00+02:00']]], 422],
            // Fehlende Zeit ist erlaubt (Gerät ohne Uhr), ein Unsinnswert nicht.
            'Zeit ist Unsinn' => [['Authorization' => 'Bearer a1b2c3d4e5f60718'],
                ['events' => [['uid' => 'x', 'card_uid' => 'deadbeef', 'at' => 'gestern']]], 422],
        ];
    }

    /**
     * @dataProvider configUrlCases
     */
    public function test_reader_config_url(?string $ip, ?string $expected, ?string $firmware = null): void
    {
        $device = \App\Models\Device::create([
            'device_name' => 'Tor', 'device_dep' => 'All', 'device_uid' => '00112233445566bb',
            'device_date' => '2026-01-01', 'device_mode' => \App\Models\Device::MODE_TIME,
            'local_ip' => $ip,
        ]);
        $device->forceFill(['firmware_version' => $firmware])->save();

        $this->assertSame($expected, $device->configUrl());
    }

    public static function configUrlCases(): array
    {
        return [
            'IPv4' => ['192.168.1.50', 'http://192.168.1.50/'],
            'IPv6 wird geklammert' => ['fd00::1', 'http://[fd00::1]/'],
            // Ab 2.5 ist / die offene Statusseite, konfiguriert wird unter /config.
            'Firmware 2.5' => ['192.168.1.50', 'http://192.168.1.50/config', '2.5'],
            'Firmware 2.4' => ['192.168.1.50', 'http://192.168.1.50/', '2.4'],
            'leer' => [null, null],
            'Leerzeichen' => ['   ', null],
            // Sonst stünde im href, was jemand ins Feld getippt hat.
            'kein gültiges Ziel' => ['nicht; eine ip', null],
            'Javascript-Versuch' => ['javascript:alert(1)', null],
        ];
    }

    /** A reader that has not reported in a day is flagged. */
    public function test_reader_is_flagged_as_silent(): void
    {
        $this->travelTo(Carbon::parse('2026-10-01 12:00:00'));
        $device = \App\Models\Device::create([
            'device_name' => 'Tor', 'device_dep' => 'All', 'device_uid' => '00112233445566cc',
            'device_date' => '2026-01-01', 'device_mode' => \App\Models\Device::MODE_TIME,
        ]);

        $this->assertTrue($device->isSilent(), 'noch nie gesehen');

        $device->markSeen('192.168.1.50');
        $this->assertFalse($device->fresh()->isSilent());

        $this->travelTo(Carbon::parse('2026-10-02 13:00:00'));
        $this->assertTrue($device->fresh()->isSilent(), 'seit über einem Tag still');
    }

    public function test_device_api_two_cards_resolve_to_same_employee(): void
    {
        $this->seed();

        foreach (['deadbeef', 'beefcafe'] as $uid) {
            // Each starts a fresh in/out cycle on its own day-state.
            $r = $this->get("/getdata.php?device_token=a1b2c3d4e5f60718&card_uid={$uid}");
            $r->assertStatus(200);
            $this->assertStringContainsString('Max Mustermann', $r->getContent());
        }

        $this->get('/getdata.php?device_token=ffffffffffffffff&card_uid=deadbeef')
            ->assertStatus(503)->assertSee('Error: Gerät nicht gefunden');
    }

    public function test_expected_minutes_per_worktime_model(): void
    {
        $monday = Carbon::parse('2026-06-08');   // workday
        $sunday = Carbon::parse('2026-06-07');   // non-workday
        $base = ['valid_from' => '2024-01-01', 'workdays' => [1, 2, 3, 4, 5]];

        $daily = new Contract($base + ['worktime_model' => Contract::MODEL_DAILY, 'target_hours' => 8]);
        $this->assertSame(480, $daily->expectedMinutesForDate($monday));
        $this->assertSame(0, $daily->expectedMinutesForDate($sunday));

        $weekly = new Contract($base + ['worktime_model' => Contract::MODEL_WEEKLY, 'target_hours' => 40]);
        $this->assertSame(480, $weekly->expectedMinutesForDate($monday)); // 40h/5

        $tracking = new Contract($base + ['worktime_model' => Contract::MODEL_TRACKING]);
        $this->assertSame(0, $tracking->expectedMinutesForDate($monday));

        $monthly = new Contract($base + ['worktime_model' => Contract::MODEL_MONTHLY, 'target_hours' => 160]);
        $this->assertGreaterThan(0, $monthly->expectedMinutesForDate($monday));
        $this->assertSame(0, $monthly->expectedMinutesForDate($sunday));
    }

    public function test_worktime_report_pdf_access(): void
    {
        $this->seed();
        $admin = Employee::where('email', 'admin@example.de')->first();
        $employee = Employee::where('email', 'max@example.de')->first();

        // Manager may download any employee's report.
        $resp = $this->actingAs($admin)->get(route('reports.worktime', [
            'employee' => $employee->id, 'year' => now()->year, 'month' => now()->month,
        ]));
        $resp->assertSuccessful();
        $this->assertStringContainsString('application/pdf', $resp->headers->get('content-type'));

        // Employee may not download someone else's report.
        $other = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'other@example.de');
        $this->actingAs($other)->get(route('reports.worktime', [
            'employee' => $employee->id, 'year' => now()->year, 'month' => now()->month,
        ]))->assertForbidden();
    }

    public function test_public_holiday_on_workday_has_zero_expected(): void
    {
        $monday = Carbon::parse('2026-06-08');   // a workday
        $base = ['valid_from' => '2024-01-01', 'workdays' => [1, 2, 3, 4, 5]];
        $daily = new Contract($base + ['worktime_model' => Contract::MODEL_DAILY, 'target_hours' => 8]);

        // Without a holiday: full Soll.
        $this->assertSame(480, $daily->expectedMinutesForDate($monday));

        // Mark it a holiday -> Soll becomes 0 (paid day off, no negative balance).
        \App\Models\Holiday::create(['date' => '2026-06-08', 'name' => 'Test-Feiertag', 'source' => 'manual']);
        \App\Models\Holiday::flushCache();

        $this->assertSame(0, $daily->expectedMinutesForDate($monday));
        $this->assertSame(480, $daily->expectedMinutesForDate(Carbon::parse('2026-06-09')));
    }

    public function test_recalc_balances_for_worked_day_and_absence_day(): void
    {
        $employee = $this->makeEmployee();
        $employee->contracts()->create([
            'valid_from' => '2024-01-01',
            'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8,
            'workdays' => [1, 2, 3, 4, 5],
            'vacation_days_per_year' => 30,
        ]);
        $employee->cards()->create([
            'card_uid' => 'AABBCCDD', 'username' => $employee->name, 'add_card' => 1,
            'device_dep' => 'Buero', 'user_date' => '2026-06-08',
        ]);

        // A worked Monday: 08:00–16:30 = 510 minutes stamped, minus the 30 min
        // statutory break (>6 h, none stamped out) = 480 net -> target met.
        UserLog::create([
            'employee_id' => $employee->id, 'card_uid' => 'AABBCCDD',
            'device_uid' => 'x', 'device_dep' => 'Buero', 'checkindate' => '2026-06-08',
            'timein' => '08:00:00', 'timeout' => '16:30:00', 'card_out' => 1,
        ]);

        $service = app(WorktimeService::class);
        $worked = $service->recalculateDay($employee, Carbon::parse('2026-06-08'));
        $this->assertSame(510, $worked->gross_minutes);
        $this->assertSame(30, $worked->break_minutes);
        $this->assertSame(480, $worked->worked_minutes);
        $this->assertSame(480, $worked->expected_minutes);
        $this->assertSame(0, $worked->balance_minutes);

        // An approved vacation Tuesday neutralizes the balance (credited).
        $employee->absences()->create([
            'type' => Absence::TYPE_VACATION, 'start_date' => '2026-06-09',
            'end_date' => '2026-06-09', 'status' => Absence::STATUS_APPROVED,
        ]);
        $vac = $service->recalculateDay($employee, Carbon::parse('2026-06-09'));
        $this->assertSame(0, $vac->worked_minutes);
        $this->assertSame(0, $vac->balance_minutes);
        $this->assertNotNull($vac->absence_id);
    }

    /**
     * The staircase is applied per day against the stamped presence; time the
     * employee already stamped out counts towards it, and a day is never pushed
     * below the threshold that triggered the deduction.
     *
     * @dataProvider breakCases
     */
    public function test_break_deduction_per_day(int $gross, int $stamped, int $expected): void
    {
        $this->assertSame($expected, app(WorktimeService::class)
            ->breakDeduction($gross, $stamped, Contract::DEFAULT_BREAK_RULES));
    }

    public static function breakCases(): array
    {
        return [
            'unter 6 h, keine Pause' => [240, 0, 0],
            'exakt 6 h' => [360, 0, 0],
            'knapp über 6 h wird auf 6 h gekappt' => [375, 0, 15],
            '6:45 -> volle 30 min' => [405, 0, 30],
            '9 h durchgestempelt' => [540, 0, 30],
            'über 9 h -> 45 min' => [660, 0, 45],
            'gestempelte 30 min decken die Pflicht' => [510, 30, 0],
            'gestempelte 15 min -> nur 15 min Rest' => [525, 15, 15],
            'großzügig gestempelt -> kein Abzug' => [600, 60, 0],
            'knapp über 6 h mit 20 min gestempelt' => [370, 20, 10],
        ];
    }

    /**
     * The tolerance is a threshold, not a deduction: below it a day counts as 0,
     * at or above it the full balance counts.
     *
     * @dataProvider toleranceCases
     */
    public function test_balance_tolerance(int $balance, int $tolerance, int $expected): void
    {
        $this->assertSame($expected, app(WorktimeService::class)->applyTolerance($balance, $tolerance));
    }

    public static function toleranceCases(): array
    {
        return [
            '+4 min verfällt' => [4, 5, 0],
            '-4 min verfällt' => [-4, 5, 0],
            'exakt +5 min zählt voll' => [5, 5, 5],
            'exakt -5 min zählt voll' => [-5, 5, -5],
            '-30 min zählt voll, nicht gekürzt' => [-30, 5, -30],
            '+90 min zählt voll' => [90, 5, 90],
            'punktgenau 0' => [0, 5, 0],
            'Toleranz 0 schaltet ab' => [1, 0, 1],
            'größere Toleranz' => [-14, 15, 0],
        ];
    }

    /**
     * The operator picks how balances read; the same minutes render three ways.
     *
     * @dataProvider balanceFormatCases
     */
    public function test_balance_format_follows_the_setting(string $format, int $minutes, string $expected): void
    {
        Setting::put('overtime_format', $format);
        BalanceFormat::forget();

        $this->assertSame($expected, BalanceFormat::make($minutes));
    }

    public static function balanceFormatCases(): array
    {
        return [
            'dezimal: 90 min sind anderthalb Stunden' => [BalanceFormat::DECIMAL, 90, '1,5 h'],
            'dezimal: glatte Werte bleiben glatt' => [BalanceFormat::DECIMAL, 480, '8 h'],
            'dezimal: zwei Stellen halten die Minute' => [BalanceFormat::DECIMAL, 14, '0,23 h'],
            'dezimal: Vorzeichen bleibt' => [BalanceFormat::DECIMAL, -90, '-1,5 h'],
            'dezimal: Null' => [BalanceFormat::DECIMAL, 0, '0 h'],
            'hhmm' => [BalanceFormat::HHMM, 90, '1:30'],
            'hhmm: Vorzeichen bleibt' => [BalanceFormat::HHMM, -90, '-1:30'],
            'hhmm: Null' => [BalanceFormat::HHMM, 0, '0:00'],
            'minuten' => [BalanceFormat::MINUTES, 90, '90 min'],
            'minuten: Tausenderpunkt' => [BalanceFormat::MINUTES, 1234, '1.234 min'],
            'minuten: Vorzeichen bleibt' => [BalanceFormat::MINUTES, -90, '-90 min'],
            'unbekannter Wert faellt auf den Standard zurueck' => ['bogus', 90, '1,5 h'],
        ];
    }

    /** Without the setting written, balances read as decimal hours. */
    public function test_balance_format_defaults_to_decimal_hours(): void
    {
        $this->assertSame(BalanceFormat::DECIMAL, BalanceFormat::current());
        $this->assertSame('1,5 h', BalanceFormat::make(90));
    }

    /** Ist/Soll/Pause are spans, not deviations — the setting must not touch them. */
    public function test_hhmm_stays_hhmm_whatever_the_setting_says(): void
    {
        Setting::put('overtime_format', BalanceFormat::MINUTES);
        BalanceFormat::forget();

        $this->assertSame('8:00', WorktimeReport::hhmm(480));
        $this->assertSame('480 min', WorktimeReport::saldo(480));
    }

    /** Contract with a vacation entitlement, valid from the given date. */
    private function makeEmployeeWithVacation(?float $days, string $validFrom = '2024-01-01', string $email = 'v@example.de'): Employee
    {
        $employee = $this->makeEmployee(Employee::ROLE_EMPLOYEE, $email);
        $employee->contracts()->create([
            'valid_from' => $validFrom,
            'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8,
            'workdays' => [1, 2, 3, 4, 5],
            'vacation_days_per_year' => $days,
        ]);

        return $employee;
    }

    /**
     * Unused days from last year used to vanish on January 1st: the dashboard
     * showed the full entitlement again and nothing recorded what was left.
     */
    public function test_unused_vacation_carries_into_the_next_year(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->makeEmployeeWithVacation(30, validFrom: '2025-01-01');

        // 2025: fünf Arbeitstage genommen, 25 bleiben offen.
        $this->approveVacation($employee, '2025-03-03', '2025-03-07');

        $this->assertSame(25.0, $employee->vacationCarryover(2026));
        $this->assertSame(30.0, $employee->vacationBalance(2026), 'das Jahr selbst bleibt unberührt');
        $this->assertSame(55.0, $employee->vacationAvailable(2026), 'Anspruch plus Übertrag');
    }

    /** Two years without vacation stack up — nothing expires on its own yet. */
    public function test_carryover_accumulates_over_several_years(): void
    {
        $this->travelTo(Carbon::parse('2027-06-01 12:00:00'));
        $employee = $this->makeEmployeeWithVacation(30, validFrom: '2025-01-01');

        $this->approveVacation($employee, '2025-03-03', '2025-03-07');   // 5 Tage
        $this->approveVacation($employee, '2026-03-02', '2026-03-13');   // 10 Tage

        $this->assertSame(45.0, $employee->vacationCarryover(2027), '25 aus 2025 plus 20 aus 2026');
    }

    /** Taking more than the entitlement leaves a negative carry-over. */
    public function test_overdrawn_vacation_carries_as_a_minus(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->makeEmployeeWithVacation(5, validFrom: '2025-01-01');

        // Zehn Arbeitstage bei fünf Tagen Anspruch.
        $this->approveVacation($employee, '2025-03-03', '2025-03-14');

        $this->assertSame(-5.0, $employee->vacationCarryover(2026));
        $this->assertSame(0.0, $employee->vacationAvailable(2026), '5 Anspruch minus 5 Vorgriff');
    }

    /**
     * The calculation must not reach into years that predate the contract or
     * the go-live date — there the entitlement exists on paper while no taken
     * vacation was ever recorded, so each such year would add a full year of
     * days out of nowhere.
     */
    public function test_carryover_starts_at_the_contract_and_the_go_live_date(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->makeEmployeeWithVacation(30, validFrom: '2024-01-01');

        // Ohne Grenze wären das 2024 + 2025 = 60 Tage.
        $this->assertSame(60.0, $employee->vacationCarryover(2026));

        Setting::put('tracking_start', '2025-07-01');
        Setting::flushCache();
        $this->assertSame(30.0, $employee->fresh()->vacationCarryover(2026), 'nur noch ab 2025');
    }

    /** A year without a maintained entitlement contributes nothing, not a minus. */
    public function test_year_without_entitlement_is_skipped_in_the_carryover(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->makeEmployeeWithVacation(null, validFrom: '2025-01-01');
        $this->approveVacation($employee, '2025-03-03', '2025-03-07');

        $this->assertSame(0.0, $employee->vacationCarryover(2026),
            'ohne gepflegten Anspruch kein Minusübertrag');
    }

    /** No contract at all, no carry-over. */
    public function test_employee_without_a_contract_has_no_carryover(): void
    {
        $employee = $this->makeEmployee();

        $this->assertSame(0.0, $employee->vacationCarryover(2026));
        $this->assertNull($employee->vacationAvailable(2026));
    }

    /** The monthly report hands the carry-over on so the Nachweis can show it. */
    public function test_report_reports_the_carryover(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
        $employee = $this->makeEmployeeWithVacation(30, validFrom: '2025-01-01');
        $this->approveVacation($employee, '2025-03-03', '2025-03-07');

        $report = app(WorktimeReport::class)->forMonth($employee, 2026, 6);

        $this->assertSame(25.0, $report['vacation_carryover']);
        $this->assertSame(30.0, $report['vacation_entitlement']);
    }

    /** Employee with a contract that has an expiry rule for the extra days. */
    private function employeeWithExpiryRule(string $rule, float $days = 30, string $email = 'x@example.de'): Employee
    {
        $employee = $this->makeEmployee(Employee::ROLE_EMPLOYEE, $email);
        $employee->contracts()->create([
            'valid_from' => '2025-01-01',
            'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8,
            'workdays' => [1, 2, 3, 4, 5],
            'vacation_days_per_year' => $days,
            'extra_vacation_expiry' => $rule,
        ]);

        return $employee->fresh();
    }

    /** Four weeks in the contract's own workdays, capped at the entitlement. */
    public function test_statutory_share_follows_the_contract_workdays(): void
    {
        $fiveDays = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_NONE, 30, 'five@example.de');
        $this->assertSame(20.0, \App\Services\VacationAccount::statutoryDays(
            $fiveDays->contractForVacationYear(2025)
        ), 'Fünftagewoche: vier Wochen sind 20 Tage');

        $sixDays = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'six@example.de');
        $sixDays->contracts()->create([
            'valid_from' => '2025-01-01', 'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8, 'workdays' => [1, 2, 3, 4, 5, 6], 'vacation_days_per_year' => 30,
        ]);
        $this->assertSame(24.0, \App\Services\VacationAccount::statutoryDays(
            $sixDays->fresh()->contractForVacationYear(2025)
        ), 'Sechstagewoche: die 24 Werktage des BUrlG');
    }

    /**
     * With no agreement nothing expires — 30 days untouched carry over whole.
     */
    public function test_without_a_rule_everything_carries_over(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_NONE, 30, 'none@example.de');

        $split = $employee->vacationCarryoverSplit(2026);
        $this->assertSame(20.0, $split->statutory);
        $this->assertSame(10.0, $split->extra);
        $this->assertSame(30.0, $split->total());
    }

    /** "Expires on 31.12." drops the extra days and keeps the statutory ones. */
    public function test_year_end_rule_drops_only_the_extra_days(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_YEAR_END, 30, 'ye@example.de');

        $split = $employee->vacationCarryoverSplit(2026);
        $this->assertSame(20.0, $split->statutory, 'der gesetzliche Teil bleibt');
        $this->assertSame(0.0, $split->extra, 'der Mehrurlaub ist weg');
    }

    /** "Expires on 31.03." keeps the extra days until that date, then drops them. */
    public function test_march_rule_keeps_the_extra_days_until_the_deadline(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_MARCH_31, 30, 'mar@example.de');

        $before = $employee->vacationCarryoverSplit(2026, Carbon::parse('2026-03-15'));
        $this->assertSame(10.0, $before->extra, 'vor dem 31.03. noch da');

        $onDeadline = $employee->vacationCarryoverSplit(2026, Carbon::parse('2026-03-31'));
        $this->assertSame(10.0, $onDeadline->extra, 'am Stichtag selbst noch da');

        $after = $employee->vacationCarryoverSplit(2026, Carbon::parse('2026-04-01'));
        $this->assertSame(0.0, $after->extra, 'danach verfallen');
        $this->assertSame(20.0, $after->statutory, 'der gesetzliche Teil bleibt auch danach');
    }

    /** Extra days from two years back are gone under the March rule. */
    public function test_march_rule_does_not_keep_older_extra_days(): void
    {
        $this->travelTo(Carbon::parse('2027-06-01 12:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_MARCH_31, 30, 'old@example.de');

        // 2025 und 2026 ohne Urlaub: nur der Mehrurlaub aus 2026 kann noch leben.
        $split = $employee->vacationCarryoverSplit(2027, Carbon::parse('2027-02-01'));
        $this->assertSame(40.0, $split->statutory, 'zweimal 20 gesetzlich');
        $this->assertSame(10.0, $split->extra, 'nur der Mehrurlaub aus dem Vorjahr');
    }

    /**
     * Taken days come off the pot that expires first, so what survives is what
     * lasts longest — the reading that favours the employee.
     */
    public function test_taken_days_come_off_the_extra_pot_first(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_YEAR_END, 30, 'ord@example.de');

        // 2025: zehn Arbeitstage Urlaub — genau der Mehrurlaub.
        $this->approveVacation($employee, '2025-03-03', '2025-03-14');

        $split = $employee->vacationCarryoverSplit(2026);
        $this->assertSame(20.0, $split->statutory, 'der gesetzliche Teil ist unangetastet');
        $this->assertSame(0.0, $split->extra);
        $this->assertSame(20.0, $split->total(), 'volle vier Wochen gehen über');
    }

    /**
     * The notice is the point of the whole exercise: without proof that the
     * employer asked and warned, statutory vacation does not expire at all.
     */
    public function test_notice_records_the_state_it_showed(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01 10:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_MARCH_31, 30, 'n1@example.de');

        $notice = app(\App\Services\VacationNotifier::class)->noticeFor($employee, 2026);

        $this->assertNotNull($notice);
        $this->assertSame(2026, $notice->year);
        // 30 Anspruch plus Übertrag aus 2025. Der Mehrurlaub von 2025 war am
        // 31.03.2026 fällig und ist im November weg, die 20 gesetzlichen nicht.
        $this->assertSame(50.0, $notice->remaining_days);
        // Aufgeteilt nach Töpfen, über beide Jahre: gesetzlich sind die 20 aus
        // dem Übertrag plus die 20 aus 2026, Mehrurlaub die 10 aus 2026.
        $this->assertSame(40.0, $notice->statutory_days);
        $this->assertSame(10.0, $notice->extra_days);
        $this->assertSame(
            $notice->remaining_days,
            $notice->statutory_days + $notice->extra_days,
            'die Töpfe müssen den offenen Rest ergeben',
        );
        $this->assertSame('2027-03-31', $notice->deadline->toDateString(), 'Frist aus der Vertragsregel');
        $this->assertNull($notice->acknowledged_at);
    }

    /** Without an agreed expiry there is no deadline to state. */
    public function test_notice_states_no_deadline_without_a_rule(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01 10:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_NONE, 30, 'n2@example.de');

        $notice = app(\App\Services\VacationNotifier::class)->noticeFor($employee, 2026);

        $this->assertNull($notice->deadline, 'eine Frist zu erfinden wäre eine falsche Belehrung');
    }

    /** Nothing open, nothing to warn about. */
    public function test_no_notice_when_nothing_is_open(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01 10:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_YEAR_END, 20, 'n3@example.de');
        // 20 Anspruch, 20 genommen, kein Übertrag (Mehrurlaub verfällt, gesetzlich = 20 … )
        $employee->contracts()->first()->update(['valid_from' => '2026-01-01']);
        $this->approveVacation($employee, '2026-02-02', '2026-02-27');   // 20 Arbeitstage

        $this->assertSame(0.0, $employee->fresh()->vacationAvailable(2026));
        $this->assertNull(app(\App\Services\VacationNotifier::class)->noticeFor($employee->fresh(), 2026));
    }

    /** A second run refreshes an unacknowledged notice instead of adding one. */
    public function test_notice_is_refreshed_while_unacknowledged(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01 10:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_NONE, 30, 'n4@example.de');
        $notifier = app(\App\Services\VacationNotifier::class);

        $first = $notifier->noticeFor($employee, 2026);
        $this->assertSame(60.0, $first->remaining_days);

        // Zwischendurch Urlaub genommen, dann erneut aufgerufen. Er muss vor dem
        // Stichtag liegen — spätere Tage zählen zu Recht noch nicht mit.
        $this->approveVacation($employee, '2026-10-05', '2026-10-09');
        $second = $notifier->noticeFor($employee->fresh(), 2026);

        $this->assertSame($first->id, $second->id, 'dieselbe Belehrung, aufgefrischt');
        $this->assertSame(55.0, $second->remaining_days);
        $this->assertSame(1, \App\Models\VacationNotice::count());
    }

    /** Once acknowledged the notice is evidence and must not be rewritten. */
    public function test_acknowledged_notice_is_frozen(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01 10:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_NONE, 30, 'n5@example.de');
        $notifier = app(\App\Services\VacationNotifier::class);

        $notice = $notifier->noticeFor($employee, 2026);
        $notice->acknowledge();
        $acknowledgedAt = $notice->acknowledged_at;

        // Vor dem Stichtag, damit der Test etwas beweist: ohne das Einfrieren
        // stünden hier 55 statt der festgehaltenen 60.
        $this->approveVacation($employee, '2026-10-05', '2026-10-09');
        $this->assertSame(55.0, $employee->fresh()->vacationAvailable(2026, Carbon::now()),
            'gerechnet wären es jetzt 55');

        $again = $notifier->noticeFor($employee->fresh(), 2026);

        $this->assertSame(60.0, $again->remaining_days, 'der Stand von damals bleibt stehen');
        $this->assertEquals($acknowledgedAt, $again->acknowledged_at);
    }

    /** Acknowledging twice changes nothing. */
    public function test_acknowledging_twice_keeps_the_first_timestamp(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01 10:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_NONE, 30, 'n6@example.de');
        $notice = app(\App\Services\VacationNotifier::class)->noticeFor($employee, 2026);

        $notice->acknowledge();
        $first = $notice->acknowledged_at;

        $this->travelTo(Carbon::parse('2026-11-02 10:00:00'));
        $notice->acknowledge();

        $this->assertEquals($first, $notice->fresh()->acknowledged_at);
    }

    /** The page renders for an ordinary employee and records the acknowledgement. */
    public function test_vacation_page_lets_an_employee_acknowledge(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01 10:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_MARCH_31, 30, 'page@example.de');

        $this->actingAs($employee)->get('/admin/my-vacation')->assertSuccessful();

        \Livewire\Livewire::actingAs($employee)
            ->test(\App\Filament\Pages\MyVacation::class)
            ->assertSuccessful()
            ->call('acknowledge');

        $this->assertNotNull($employee->vacationNoticeFor(2026)?->acknowledged_at);
    }

    /** Als angemeldete Person über den api-Guard, wie nach dem OAuth-Login. */
    private function mcp(array $payload, ?Employee $as = null)
    {
        if ($as !== null) {
            Passport::actingAs($as, ['mcp']);
        }

        return $this->withHeaders(['Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp/zeiterfassung', $payload + ['jsonrpc' => '2.0', 'id' => 1]);
    }

    private function mcpText($response): string
    {
        return (string) ($response->json('result.content.0.text') ?? '');
    }

    private function mcpCall(Employee $as, string $tool, array $arguments = [])
    {
        return $this->mcp([
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ], as: $as);
    }

    /**
     * Without the OAuth keys the login dies with a bare "Invalid key supplied"
     * from a third-party library. The settings page has to say so beforehand.
     */
    public function test_settings_report_missing_oauth_keys(): void
    {
        $admin = $this->makeEmployee(Employee::ROLE_ADMIN, 'keys@example.de');
        $private = \Laravel\Passport\Passport::keyPath('oauth-private.key');
        $backup = is_file($private) ? file_get_contents($private) : null;

        try {
            if ($backup !== null) {
                unlink($private);
            }

            $this->actingAs($admin)->get('/admin/manage-settings')
                ->assertSuccessful()
                ->assertSee('Anmeldung nicht möglich', escape: false)
                ->assertSee('passport:keys', escape: false);
        } finally {
            if ($backup !== null) {
                file_put_contents($private, $backup);
                chmod($private, 0600);
            }
        }
    }

    /** Keys from the environment need no files at all. */
    public function test_settings_accept_keys_from_the_environment(): void
    {
        $admin = $this->makeEmployee(Employee::ROLE_ADMIN, 'keys-env@example.de');
        config([
            'passport.private_key' => '-----BEGIN PRIVATE KEY-----\nx\n-----END PRIVATE KEY-----',
            'passport.public_key' => '-----BEGIN PUBLIC KEY-----\nx\n-----END PUBLIC KEY-----',
        ]);

        $this->actingAs($admin)->get('/admin/manage-settings')
            ->assertSuccessful()
            ->assertSee('aus der Umgebung', escape: false);
    }

    /** With the keys in place it says so instead. */
    public function test_settings_report_working_oauth_keys(): void
    {
        $admin = $this->makeEmployee(Employee::ROLE_ADMIN, 'keys-ok@example.de');

        $this->assertFileExists(\Laravel\Passport\Passport::keyPath('oauth-private.key'),
            'ohne Schlüssel sagt dieser Test nichts aus');

        $this->actingAs($admin)->get('/admin/manage-settings')
            ->assertSuccessful()
            ->assertSee('Einsatzbereit', escape: false);
    }

    /** Behind this endpoint are personnel records: no login, no answer. */
    public function test_mcp_requires_a_login(): void
    {
        $this->mcp(['method' => 'tools/list'])->assertStatus(401);
    }

    /** The OAuth metadata a client needs to start the login is published. */
    public function test_mcp_publishes_its_oauth_metadata(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource')
            ->assertStatus(200)
            ->assertJsonStructure(['resource', 'authorization_servers']);

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertStatus(200)
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonStructure(['authorization_endpoint', 'token_endpoint', 'registration_endpoint']);
    }

    /** The tools are offered once logged in. */
    public function test_mcp_lists_its_tools(): void
    {
        $employee = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'mcp-list@example.de');

        $names = collect($this->mcp(['method' => 'tools/list'], as: $employee)->json('result.tools'))
            ->pluck('name')->all();

        $this->assertEqualsCanonicalizing([
            'employee-lookup', 'work-time-overview', 'overtime-balance',
            'vacation-balance', 'absence-overview',
        ], $names);
    }

    /**
     * The point of the OAuth switch: the server knows who is asking. An
     * employee sees their own figures without naming an id.
     */
    public function test_mcp_defaults_to_the_logged_in_person(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->makeEmployeeWithVacation(30, validFrom: '2026-01-01', email: 'self@example.de');

        $text = $this->mcpText($this->mcpCall($employee, 'vacation-balance'));

        $this->assertStringContainsString($employee->name, $text);
        $this->assertStringContainsString('Anspruch:            30 Tage', $text);
    }

    /** And it refuses to show them somebody else's. */
    public function test_mcp_refuses_another_persons_data(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $me = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'me@example.de');
        $other = $this->makeEmployeeWithVacation(30, validFrom: '2026-01-01', email: 'other@example.de');

        foreach (['vacation-balance', 'overtime-balance'] as $tool) {
            $response = $this->mcpCall($me, $tool, ['employee_id' => $other->id]);
            $this->assertTrue($response->json('result.isError'), $tool);
            $this->assertStringNotContainsString($other->name, $this->mcpText($response), $tool);
        }

        $response = $this->mcpCall($me, 'work-time-overview', [
            'employee_id' => $other->id, 'from' => '2026-01-01', 'to' => '2026-01-31',
        ]);
        $this->assertTrue($response->json('result.isError'));
    }

    /** HR may ask about anyone. */
    public function test_mcp_lets_hr_query_anyone(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $hr = $this->makeEmployee(Employee::ROLE_HR, 'hr@example.de');
        $other = $this->makeEmployeeWithVacation(30, validFrom: '2026-01-01', email: 'staff@example.de');

        $text = $this->mcpText($this->mcpCall($hr, 'vacation-balance', ['employee_id' => $other->id]));

        $this->assertStringContainsString($other->name, $text);
        $this->assertStringContainsString('Anspruch:            30 Tage', $text);
    }

    /** A staff list is itself information about other people. */
    public function test_mcp_employee_list_is_for_hr_only(): void
    {
        $this->seed();
        $worker = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'worker@example.de');
        $hr = Employee::where('email', 'admin@example.de')->first();

        $ownView = $this->mcpText($this->mcpCall($worker, 'employee-lookup', ['query' => 'max']));
        $this->assertStringContainsString('Ihre Kennung', $ownView);
        $this->assertStringNotContainsString('Max Mustermann', $ownView);

        $hrView = $this->mcpText($this->mcpCall($hr, 'employee-lookup', ['query' => 'max']));
        $this->assertStringContainsString('Max Mustermann', $hrView);
    }

    /** Absences fall back to one's own, whatever id is sent. */
    public function test_mcp_absences_stay_personal_without_hr_rights(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $me = $this->makeEmployeeWithVacation(30, validFrom: '2026-01-01', email: 'abs-me@example.de');
        $other = $this->makeEmployeeWithVacation(30, validFrom: '2026-01-01', email: 'abs-other@example.de');
        $this->approveVacation($me, '2026-03-02', '2026-03-06');
        $this->approveVacation($other, '2026-04-06', '2026-04-10');

        $text = $this->mcpText($this->mcpCall($me, 'absence-overview'));

        $this->assertStringContainsString('02.03.2026', $text);
        $this->assertStringNotContainsString('06.04.2026', $text, 'fremde Abwesenheiten bleiben draußen');
    }

    /** The vacation answer must carry the legal caveat. */
    public function test_mcp_vacation_answer_separates_the_two_pots(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->employeeWithExpiryRule(Contract::EXTRA_VACATION_YEAR_END, 30, 'mcp@example.de');

        $text = $this->mcpText($this->mcpCall($employee, 'vacation-balance'));

        $this->assertStringContainsString('davon gesetzlich 20, Mehrurlaub 10', $text);
        $this->assertStringContainsString('zum 31.12.', $text);
        $this->assertStringContainsString('§ 7 Abs. 3 BUrlG', $text,
            'der Hinweis zum gesetzlichen Urlaub gehört in die Antwort');
    }

    /** A range beyond the cap is refused instead of building a giant answer. */
    public function test_mcp_refuses_an_oversized_range(): void
    {
        $employee = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'range@example.de');

        $response = $this->mcpCall($employee, 'work-time-overview', [
            'from' => '2026-01-01', 'to' => '2026-12-31',
        ]);

        $this->assertTrue($response->json('result.isError'));
        $this->assertStringContainsString('62 Tage', $this->mcpText($response));
    }

    private function approveVacation(Employee $employee, string $start, string $end, bool $halfDay = false): void
    {
        $employee->absences()->create([
            'type' => Absence::TYPE_VACATION,
            'start_date' => $start,
            'end_date' => $end,
            'status' => Absence::STATUS_APPROVED,
            'half_day' => $halfDay,
        ]);
    }

    /** Vacation is spent in workdays — a Mon-Sun request costs five days, not seven. */
    public function test_vacation_skips_weekends_and_holidays(): void
    {
        $employee = $this->makeEmployeeWithVacation(30);

        // 2026-03-02 is a Monday; 03-08 the Sunday after.
        $this->approveVacation($employee, '2026-03-02', '2026-03-08');
        $this->assertSame(5.0, $employee->vacationTaken(2026));

        // Good Friday 2026 (2026-04-03) falls inside Mon-Fri and must not count.
        \App\Models\Holiday::create(['date' => '2026-04-03', 'name' => 'Karfreitag', 'region' => 'DE-SN']);
        \App\Models\Holiday::flushCache();
        $this->approveVacation($employee, '2026-03-30', '2026-04-03');

        $this->assertSame(9.0, $employee->vacationTaken(2026), 'vier Arbeitstage plus Karfreitag frei');
    }

    /** A half day is only meant for a single-day request. */
    public function test_half_day_vacation_counts_as_a_half_workday(): void
    {
        $employee = $this->makeEmployeeWithVacation(30);
        $this->approveVacation($employee, '2026-03-02', '2026-03-02', halfDay: true);

        $this->assertSame(0.5, $employee->vacationTaken(2026));
        $this->assertSame(29.5, $employee->vacationBalance(2026));
    }

    /**
     * The entitlement used to be read off a fixed June 1st probe, so anyone
     * hired later in the year silently got zero — and the tile then showed the
     * days taken as a negative "remaining" figure.
     */
    public function test_entitlement_is_found_for_a_contract_starting_late_in_the_year(): void
    {
        $employee = $this->makeEmployeeWithVacation(30, validFrom: '2026-08-01');
        $this->approveVacation($employee, '2026-09-01', '2026-09-04');

        $this->assertSame(30.0, $employee->vacationEntitlement(2026));
        $this->assertSame(4.0, $employee->vacationTaken(2026));
        $this->assertSame(26.0, $employee->vacationBalance(2026));
    }

    /** Without an entitlement on file there is no remainder to report — not a negative one. */
    public function test_missing_entitlement_reads_as_unknown_not_as_a_negative_balance(): void
    {
        $employee = $this->makeEmployeeWithVacation(null);
        $this->approveVacation($employee, '2026-03-02', '2026-03-06');

        $this->assertNull($employee->vacationEntitlement(2026));
        $this->assertNull($employee->vacationBalance(2026));
        $this->assertSame(5.0, $employee->vacationTaken(2026));
    }

    /**
     * The April report is the state as of April 30th: a July holiday booked
     * months ahead must not already show up in it.
     */
    public function test_report_counts_vacation_only_up_to_the_month_shown(): void
    {
        $this->travelTo(Carbon::parse('2026-09-21 12:00:00'));

        $employee = $this->makeEmployeeWithVacation(30);
        $this->approveVacation($employee, '2026-03-02', '2026-03-06');  // 5 Tage, vor April
        $this->approveVacation($employee, '2026-07-06', '2026-07-17');  // 10 Tage Sommerurlaub

        $april = app(WorktimeReport::class)->forMonth($employee, 2026, 4);
        $this->assertSame('2026-04-30', $april['as_of']->toDateString());
        $this->assertSame(5.0, $april['vacation_taken'], 'der Sommerurlaub war im April noch nicht');
        $this->assertSame(25.0, $april['vacation_left']);

        $september = app(WorktimeReport::class)->forMonth($employee, 2026, 9);
        $this->assertSame('2026-09-21', $september['as_of']->toDateString(), 'laufender Monat: heute');
        $this->assertSame(15.0, $september['vacation_taken']);
        $this->assertSame(15.0, $september['vacation_left']);
    }

    /**
     * Only the running month stops at today. A future month stops at its own
     * month end, otherwise the cut-off would sit before the month shown and the
     * Nachweis would contradict itself.
     */
    public function test_cut_off_for_a_future_month_is_its_month_end(): void
    {
        $this->travelTo(Carbon::parse('2026-09-29 12:00:00'));

        $employee = $this->makeEmployeeWithVacation(30);
        $this->approveVacation($employee, '2026-12-21', '2026-12-24');   // Mo-Do, 4 Tage

        $december = app(WorktimeReport::class)->forMonth($employee, 2026, 12);

        $this->assertSame('2026-12-31', $december['as_of']->toDateString());
        $this->assertSame(4.0, $december['vacation_taken']);
        $this->assertSame(26.0, $december['vacation_left']);
    }

    /** A request straddling the cut-off counts only with the days before it. */
    public function test_vacation_across_the_cut_off_counts_only_the_days_within(): void
    {
        $this->travelTo(Carbon::parse('2026-09-21 12:00:00'));

        $employee = $this->makeEmployeeWithVacation(30);
        // Mo 2026-01-26 bis Fr 2026-02-06: je fünf Arbeitstage links und rechts
        // des Monatswechsels, und kein Feiertag dazwischen.
        $this->approveVacation($employee, '2026-01-26', '2026-02-06');

        $this->assertSame(5.0, app(WorktimeReport::class)->forMonth($employee, 2026, 1)['vacation_taken']);
        $this->assertSame(10.0, $employee->vacationTaken(2026));
    }

    /** A request starting in December counts its January days towards the new year. */
    public function test_vacation_across_new_year_counts_in_both_years(): void
    {
        $employee = $this->makeEmployeeWithVacation(30);
        // Mo 2025-12-29 bis Fr 2026-01-02.
        $this->approveVacation($employee, '2025-12-29', '2026-01-02');

        $this->assertSame(3.0, $employee->vacationTaken(2025), '29., 30., 31.12.');
        $this->assertSame(2.0, $employee->vacationTaken(2026), '1. und 2.1.');
    }

    /**
     * The year balance stops at the cut-off too, not at today.
     *
     * Ohne Vertrag baut der Bericht selbst kein Soll auf, sodass allein die hier
     * gesetzte Juni-Zeile zählt — sie liegt außerhalb beider Anzeigefenster und
     * wird vom Neuberechnen nicht angefasst.
     */
    public function test_year_balance_stops_at_the_month_shown(): void
    {
        $this->travelTo(Carbon::parse('2026-09-21 12:00:00'));

        $employee = $this->makeEmployee();
        $employee->workDays()->create([
            'work_date' => '2026-06-15', 'period' => '2026-06',
            'worked_minutes' => 600, 'expected_minutes' => 480, 'balance_minutes' => 120,
            'raw_balance_minutes' => 120, 'break_minutes' => 0,
        ]);

        $april = app(WorktimeReport::class)->forMonth($employee, 2026, 4);
        $this->assertSame(0, $april['year_balance'], 'der Juni zählt im April-Nachweis nicht mit');
        $this->assertSame(0, $april['total_balance']);

        $september = app(WorktimeReport::class)->forMonth($employee, 2026, 9);
        $this->assertSame(120, $september['year_balance'], 'bis heute gerechnet ist er dabei');
    }

    private function bookAdjustment(Employee $employee, string $date, int $minutes, ?string $note = null): void
    {
        \App\Models\BalanceAdjustment::create([
            'employee_id' => $employee->id,
            'effective_date' => $date,
            'minutes' => $minutes,
            'note' => $note,
        ]);
    }

    /** A worked day plus a correction booked alongside it. */
    private function employeeWithLedgerDay(int $balanceMinutes, string $date = '2026-06-15'): Employee
    {
        $employee = $this->makeEmployee();
        $employee->workDays()->create([
            'work_date' => $date, 'period' => substr($date, 0, 7),
            'worked_minutes' => 480 + $balanceMinutes, 'expected_minutes' => 480,
            'balance_minutes' => $balanceMinutes, 'raw_balance_minutes' => $balanceMinutes,
            'break_minutes' => 0,
        ]);

        return $employee;
    }

    /** Corrections move the counter without touching the ledger. */
    public function test_balance_adjustment_shifts_the_overtime_counter(): void
    {
        $employee = $this->employeeWithLedgerDay(600);
        $this->assertSame(600, $employee->overtimeBalanceMinutes());

        $this->bookAdjustment($employee, '2026-07-01', -600, 'Altbestand bereinigt');

        $this->assertSame(0, $employee->fresh()->overtimeBalanceMinutes());
        $this->assertSame(1, $employee->workDays()->count(), 'das Arbeitszeitkonto bleibt unangetastet');
        $this->assertSame(600, (int) $employee->workDays()->sum('balance_minutes'));
    }

    /** The cut-off applies to corrections too, so a report shows the state of its month. */
    public function test_balance_adjustment_respects_the_cut_off(): void
    {
        $employee = $this->employeeWithLedgerDay(600, '2026-02-16');
        $this->bookAdjustment($employee, '2026-07-01', -600);

        $this->assertSame(600, $employee->overtimeBalanceMinutes(Carbon::parse('2026-04-30')));
        $this->assertSame(0, $employee->overtimeBalanceMinutes(Carbon::parse('2026-08-31')));
    }

    /**
     * "Set the balance" books the difference against the current state, so
     * running it twice must not deduct twice.
     */
    public function test_setting_the_balance_twice_does_not_deduct_twice(): void
    {
        $employee = $this->employeeWithLedgerDay(600);
        $asOf = Carbon::parse('2026-12-31');

        $delta = 0 - $employee->overtimeBalanceMinutes($asOf);
        $this->bookAdjustment($employee, $asOf->toDateString(), $delta);
        $this->assertSame(0, $employee->fresh()->overtimeBalanceMinutes($asOf));

        // Zweiter Lauf: die Differenz ist jetzt 0, es darf nichts mehr gebucht werden.
        $this->assertSame(0, 0 - $employee->fresh()->overtimeBalanceMinutes($asOf));
    }

    /** The employee edit page renders with the corrections tab attached. */
    public function test_employee_page_renders_with_the_adjustments_tab(): void
    {
        $this->seed();
        $admin = Employee::where('email', 'admin@example.de')->first();
        $employee = Employee::where('email', 'max@example.de')->first();
        $this->bookAdjustment($employee, '2026-01-01', -1_200, 'Altbestand bereinigt');

        $this->actingAs($admin)
            ->get('/admin/employees/'.$employee->id.'/edit')
            ->assertSuccessful();

        \Livewire\Livewire::actingAs($admin)
            ->test(\App\Filament\Resources\EmployeeResource\RelationManagers\BalanceAdjustmentsRelationManager::class, [
                'ownerRecord' => $employee,
                'pageClass' => \App\Filament\Resources\EmployeeResource\Pages\EditEmployee::class,
            ])
            ->assertSuccessful()
            ->assertSee('Altbestand bereinigt');
    }

    /**
     * The "Saldo setzen" button through the actual UI: it books the difference,
     * and running it a second time books nothing because there is none left.
     */
    public function test_set_balance_action_books_the_difference_once(): void
    {
        $admin = $this->makeEmployee(Employee::ROLE_ADMIN, 'boss@example.de');
        $employee = $this->employeeWithLedgerDay(1_200, '2026-06-15');

        $run = fn () => \Livewire\Livewire::actingAs($admin)
            ->test(\App\Filament\Resources\EmployeeResource\RelationManagers\BalanceAdjustmentsRelationManager::class, [
                'ownerRecord' => $employee,
                'pageClass' => \App\Filament\Resources\EmployeeResource\Pages\EditEmployee::class,
            ])
            ->callTableAction('setBalance', data: [
                'effective_date' => '2026-12-31',
                'minutes' => 0,
                'note' => 'Altbestand bereinigt',
            ])
            ->assertHasNoTableActionErrors();

        $run();
        $this->assertSame(1, $employee->balanceAdjustments()->count());
        $this->assertSame(-1_200, (int) $employee->balanceAdjustments()->sum('minutes'));
        $this->assertSame(0, $employee->fresh()->overtimeBalanceMinutes());
        $this->assertSame($admin->id, $employee->balanceAdjustments()->first()->created_by);

        $run();
        $this->assertSame(1, $employee->balanceAdjustments()->count(), 'kein zweiter Abzug');
        $this->assertSame(0, $employee->fresh()->overtimeBalanceMinutes());
    }

    /** A correction booked on January 1st belongs to the new year, not the carryover. */
    public function test_new_year_correction_lands_in_the_new_year_not_the_carryover(): void
    {
        $this->travelTo(Carbon::parse('2027-03-15 12:00:00'));

        $employee = $this->employeeWithLedgerDay(600, '2026-06-15');
        $this->bookAdjustment($employee, '2027-01-01', -600, 'Altbestand bereinigt');

        $report = app(WorktimeReport::class)->forMonth($employee, 2027, 3);

        $this->assertSame(600, $report['carryover'], 'das Vorjahr bleibt, wie es war');
        $this->assertSame(-600, $report['year_balance'], 'die Bereinigung zählt ins neue Jahr');
        $this->assertSame(0, $report['total_balance']);
    }

    /** Booked on December 31st it belongs to the old year instead. */
    public function test_year_end_correction_lands_in_the_carryover(): void
    {
        $this->travelTo(Carbon::parse('2027-03-15 12:00:00'));

        $employee = $this->employeeWithLedgerDay(600, '2026-06-15');
        $this->bookAdjustment($employee, '2026-12-31', -600);

        $report = app(WorktimeReport::class)->forMonth($employee, 2027, 3);

        $this->assertSame(0, $report['carryover']);
        $this->assertSame(0, $report['year_balance']);
        $this->assertSame(0, $report['total_balance']);
    }

    /**
     * Samstag bis Freitag bei einer Mo–Fr-Woche sind fünf Tage, nicht sieben —
     * im Verbrauch wie in der Abwesenheitsübersicht des Nachweises.
     */
    public function test_absence_over_a_weekend_counts_only_contract_workdays(): void
    {
        $this->travelTo(Carbon::parse('2026-09-29 12:00:00'));

        $employee = $this->makeEmployeeWithVacation(30);
        // Sa 2026-03-07 bis Fr 2026-03-13: Mo–Fr dazwischen sind fünf Tage.
        $this->approveVacation($employee, '2026-03-07', '2026-03-13');
        app(WorktimeService::class)->recalculateForAbsence($employee->absences()->first());

        $this->assertSame(5.0, $employee->vacationTaken(2026));

        $report = app(WorktimeReport::class)->forMonth($employee, 2026, 3);
        $this->assertSame([Absence::TYPE_VACATION => 5.0], $report['absence_days']);
    }

    /** A Saturday-worker's contract moves the count with it. */
    public function test_absence_counts_follow_the_contract_workdays(): void
    {
        $this->travelTo(Carbon::parse('2026-09-29 12:00:00'));

        $employee = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'sat@example.de');
        $employee->contracts()->create([
            'valid_from' => '2024-01-01',
            'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8,
            'workdays' => [2, 3, 4, 5, 6],   // Di–Sa
            'vacation_days_per_year' => 30,
        ]);
        $this->approveVacation($employee, '2026-03-07', '2026-03-13');
        app(WorktimeService::class)->recalculateForAbsence($employee->absences()->first());

        // Sa 7., Di 10., Mi 11., Do 12., Fr 13. — der Montag zählt hier nicht.
        $this->assertSame(5.0, $employee->vacationTaken(2026));
        $this->assertSame(
            [Absence::TYPE_VACATION => 5.0],
            app(WorktimeReport::class)->forMonth($employee, 2026, 3)['absence_days'],
        );
    }

    /** Weekdays stored as strings must not silently empty the workday list. */
    public function test_workday_list_survives_string_values(): void
    {
        $employee = $this->makeEmployee();
        $contract = $employee->contracts()->create([
            'valid_from' => '2024-01-01',
            'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8,
            'workdays' => ['1', '2', '3', '4', '5'],
            'vacation_days_per_year' => 30,
        ]);

        $this->assertSame([1, 2, 3, 4, 5], $contract->fresh()->workdayList());
        $this->assertTrue($contract->fresh()->isWorkday(Carbon::parse('2026-03-02')), 'Montag');
        $this->assertFalse($contract->fresh()->isWorkday(Carbon::parse('2026-03-07')), 'Samstag');
    }

    private function makeHoliday(string $date, string $name, bool $halfDay = false): void
    {
        \App\Models\Holiday::create([
            'date' => $date, 'name' => $name, 'half_day' => $halfDay,
            'source' => \App\Models\Holiday::SOURCE_MANUAL,
        ]);
        \App\Models\Holiday::flushCache();
    }

    /** A full holiday costs no vacation at all; a half one costs half a day. */
    public function test_half_holidays_cost_half_a_vacation_day(): void
    {
        $this->travelTo(Carbon::parse('2027-03-01 12:00:00'));

        $employee = $this->makeEmployeeWithVacation(30);
        // Heiligabend 2026 ist ein Donnerstag, Silvester der Donnerstag darauf,
        // der 1. Weihnachtsfeiertag der Freitag dazwischen.
        $this->makeHoliday('2026-12-24', 'Heiligabend', halfDay: true);
        $this->makeHoliday('2026-12-25', '1. Weihnachtsfeiertag');
        $this->makeHoliday('2026-12-31', 'Silvester', halfDay: true);

        // Mo 21.12. bis Do 31.12.: Mo/Di/Mi voll, Do 24. halb, Fr 25. frei,
        // Mo 28. bis Mi 30. voll, Do 31. halb -> 6 volle + 2 halbe = 7.
        $this->approveVacation($employee, '2026-12-21', '2026-12-31');

        $this->assertSame(7.0, $employee->vacationTaken(2026));
        $this->assertSame(23.0, $employee->vacationBalance(2026));
    }

    /** The same factor halves the expected time for that day. */
    public function test_half_holiday_halves_the_expected_minutes(): void
    {
        $employee = $this->makeEmployeeWithVacation(30);
        $contract = $employee->contracts()->first();

        $this->makeHoliday('2026-12-24', 'Heiligabend', halfDay: true);
        $this->makeHoliday('2026-12-25', '1. Weihnachtsfeiertag');

        $this->assertSame(480, $contract->expectedMinutesForDate(Carbon::parse('2026-12-23')), 'normaler Mittwoch');
        $this->assertSame(240, $contract->expectedMinutesForDate(Carbon::parse('2026-12-24')), 'halber Tag');
        $this->assertSame(0, $contract->expectedMinutesForDate(Carbon::parse('2026-12-25')), 'ganzer Feiertag');
    }

    /** The absence overview in the Nachweis uses the same factor. */
    public function test_absence_overview_counts_half_holidays_as_half(): void
    {
        $this->travelTo(Carbon::parse('2027-03-01 12:00:00'));

        $employee = $this->makeEmployeeWithVacation(30);
        $this->makeHoliday('2026-12-24', 'Heiligabend', halfDay: true);
        $this->makeHoliday('2026-12-25', '1. Weihnachtsfeiertag');

        // Mi 23.12. voll + Do 24.12. halb + Fr 25.12. frei = 1,5 Tage.
        $this->approveVacation($employee, '2026-12-23', '2026-12-25');
        app(WorktimeService::class)->recalculateForAbsence($employee->absences()->first());

        $this->assertSame(1.5, $employee->vacationTaken(2026));
        $this->assertSame(
            [Absence::TYPE_VACATION => 1.5],
            app(WorktimeReport::class)->forMonth($employee, 2026, 12)['absence_days'],
        );
    }

    /** Public holidays are excluded from the remaining-vacation figure. */
    public function test_full_holiday_does_not_consume_vacation(): void
    {
        $this->travelTo(Carbon::parse('2027-03-01 12:00:00'));

        $employee = $this->makeEmployeeWithVacation(30);
        $this->makeHoliday('2026-05-14', 'Christi Himmelfahrt');   // Donnerstag

        // Mo 11.05. bis Fr 15.05.: fünf Werktage, einer davon Feiertag -> 4.
        $this->approveVacation($employee, '2026-05-11', '2026-05-15');

        $this->assertSame(4.0, $employee->vacationTaken(2026));
        $this->assertSame(26.0, $employee->vacationBalance(2026));
    }

    /** The import adds the two half days, without touching what is already there. */
    public function test_holiday_import_adds_half_days_and_keeps_existing_entries(): void
    {
        app(\App\Services\HolidayService::class)->sync(2026, 'DE-SN');
        \App\Models\Holiday::flushCache();

        $christmasEve = \App\Models\Holiday::where('date', 'like', '2026-12-24%')->first();
        $this->assertNotNull($christmasEve, 'Heiligabend wird angelegt');
        $this->assertTrue((bool) $christmasEve->half_day);
        $this->assertSame(0.5, \App\Models\Holiday::workFactor(Carbon::parse('2026-12-24')));

        // Ein von Hand gepflegter Eintrag bleibt, wie er ist.
        \App\Models\Holiday::where('date', 'like', '2026-12-31%')->delete();
        $this->makeHoliday('2026-12-31', 'Betriebsruhe');   // ganzer Tag, manuell
        app(\App\Services\HolidayService::class)->sync(2026, 'DE-SN');
        \App\Models\Holiday::flushCache();

        $newYearsEve = \App\Models\Holiday::where('date', 'like', '2026-12-31%')->first();
        $this->assertSame('Betriebsruhe', $newYearsEve->name);
        $this->assertFalse((bool) $newYearsEve->half_day);
    }

    /** Opting out leaves them alone. */
    public function test_holiday_import_can_skip_the_half_days(): void
    {
        app(\App\Services\HolidayService::class)->sync(2026, 'DE-SN', halfDays: false);

        $this->assertNull(\App\Models\Holiday::where('date', 'like', '2026-12-24%')->first());
    }

    /**
     * The donation hint is for whoever chose the software, not for whoever
     * clocks in on it — and a business must be able to switch it off.
     */
    public function test_donation_hint_is_admin_only_and_can_be_switched_off(): void
    {
        $admin = $this->makeEmployee(Employee::ROLE_ADMIN, 'boss@example.de');
        $worker = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'worker@example.de');

        $this->actingAs($admin)->get('/admin')->assertSee('paypal.me/krasm');
        $this->actingAs($worker)->get('/admin')->assertDontSee('paypal.me/krasm');

        Setting::put('show_donation_link', false);
        $this->actingAs($admin)->get('/admin')->assertDontSee('paypal.me/krasm');
    }

    /** Employee with a contract and a year of stampings, for the bulk tests. */
    private function employeeWithStampings(string $email, string $from, string $to): Employee
    {
        $employee = $this->makeEmployeeWithVacation(30, email: $email);
        $rows = [];
        for ($d = Carbon::parse($from); $d->lte(Carbon::parse($to)); $d->addDay()) {
            if ($d->isWeekend()) {
                continue;
            }
            $rows[] = [
                'employee_id' => $employee->id, 'card_uid' => 'C'.$employee->id,
                'device_uid' => 'a1b2c3d4e5f60718', 'device_dep' => 'All',
                'checkindate' => $d->toDateString(), 'timein' => '08:00:00',
                'timeout' => '16:45:00', 'card_out' => 1,
            ];
        }
        \App\Models\UserLog::insert($rows);

        return $employee;
    }

    /**
     * The preloading rewrite must not change a single number. Compares the
     * fast path against the day-by-day one it replaced.
     */
    public function test_preloaded_recalculation_matches_the_day_by_day_result(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->employeeWithStampings('bulk@example.de', '2026-01-01', '2026-03-31');
        $this->approveVacation($employee, '2026-02-09', '2026-02-13');
        $service = app(WorktimeService::class);

        $service->recalculateRange($employee, Carbon::parse('2026-01-01'), Carbon::parse('2026-03-31'));
        $fast = $employee->workDays()->orderBy('work_date')
            ->get(['work_date', 'worked_minutes', 'expected_minutes', 'balance_minutes', 'break_minutes'])
            ->map->toArray()->all();

        // Noch einmal, aber Tag für Tag und ohne vorgeladenes Fenster.
        $employee->workDays()->delete();
        for ($d = Carbon::parse('2026-01-01'); $d->lte(Carbon::parse('2026-03-31')); $d->addDay()) {
            $service->recalculateDay($employee, $d);
        }
        $slow = $employee->workDays()->orderBy('work_date')
            ->get(['work_date', 'worked_minutes', 'expected_minutes', 'balance_minutes', 'break_minutes'])
            ->map->toArray()->all();

        $this->assertNotEmpty($fast);
        $this->assertSame($slow, $fast);
    }

    /** Running it twice must not change anything the second time. */
    public function test_recalculation_is_stable_on_a_second_run(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 12:00:00'));
        $employee = $this->employeeWithStampings('stable@example.de', '2026-01-01', '2026-02-28');
        $service = app(WorktimeService::class);

        $service->recalculateRange($employee, Carbon::parse('2026-01-01'), Carbon::parse('2026-02-28'));
        $first = $employee->workDays()->orderBy('work_date')->get()->map->toArray()->all();

        $service->recalculateRange($employee, Carbon::parse('2026-01-01'), Carbon::parse('2026-02-28'));
        $second = $employee->workDays()->orderBy('work_date')->get()->map->toArray()->all();

        $this->assertSame($first, $second);
    }

    /**
     * Resuming must cover every unit exactly once — a chunked run that skips
     * or repeats a stretch would leave the account wrong.
     */
    public function test_chunked_run_covers_everything_when_resumed(): void
    {
        $this->travelTo(Carbon::parse('2027-06-01 12:00:00'));
        $a = $this->employeeWithStampings('chunk-a@example.de', '2025-01-01', '2026-12-31');
        $b = $this->employeeWithStampings('chunk-b@example.de', '2025-01-01', '2026-12-31');
        $service = app(WorktimeService::class);

        $from = Carbon::parse('2025-01-01');
        $to = Carbon::parse('2026-12-31');

        // Budget 0 erzwingt den kleinstmöglichen Schritt: eine Einheit je Aufruf.
        $next = 0;
        $calls = 0;
        do {
            $p = $service->recalculateMany([$a, $b], $from, $to, budgetSeconds: 0.0, resumeAt: $next);
            $next = $p['next'];
            $calls++;
            $this->assertLessThan(20, $calls, 'Fortsetzen kommt nicht voran');
        } while (! $p['done']);

        $this->assertSame(4, $p['units_total'], '2 Mitarbeiter x 2 Jahre');
        $this->assertSame(4, $calls, 'je Aufruf genau eine Einheit');

        // Gegenprobe: in einem Rutsch muss dasselbe herauskommen.
        $chunked = \App\Models\WorkDay::orderBy('employee_id')->orderBy('work_date')
            ->get(['employee_id', 'work_date', 'balance_minutes'])->map->toArray()->all();

        \App\Models\WorkDay::query()->delete();
        $service->recalculateMany([$a, $b], $from, $to, budgetSeconds: 999.0);
        $oneGo = \App\Models\WorkDay::orderBy('employee_id')->orderBy('work_date')
            ->get(['employee_id', 'work_date', 'balance_minutes'])->map->toArray()->all();

        $this->assertNotEmpty($chunked);
        $this->assertSame($oneGo, $chunked);
    }

    /** Settings are cached per request; a write must be visible immediately. */
    public function test_setting_cache_sees_its_own_writes(): void
    {
        $this->assertSame('Europe/Berlin', Setting::get('timezone', 'Europe/Berlin'));

        Setting::put('timezone', 'Europe/Lisbon');
        $this->assertSame('Europe/Lisbon', Setting::get('timezone'), 'ohne Neuladen sichtbar');

        Setting::flushCache();
        $this->assertSame('Europe/Lisbon', Setting::get('timezone'), 'auch nach dem Verwerfen');
    }

    private function kioskEmployee(string $email, string $pin = '1234', bool $enabled = true): Employee
    {
        $employee = $this->makeEmployee(Employee::ROLE_EMPLOYEE, $email);
        $employee->update(['kiosk_enabled' => $enabled, 'kiosk_pin' => $pin]);

        return $employee->fresh();
    }

    private function kiosk(string $method, string $path, array $body = [], string $token = 'a1b2c3d4e5f60718')
    {
        return $this->withHeader('Authorization', "Bearer {$token}")
            ->json($method, "/api/v1/kiosk{$path}", $body);
    }

    /** The list shows only who may actually use it. */
    public function test_kiosk_list_only_shows_released_employees_with_a_pin(): void
    {
        $this->seed();
        $ready = $this->kioskEmployee('ready@example.de');
        $noPin = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'nopin@example.de');
        $noPin->update(['kiosk_enabled' => true]);              // freigeschaltet, aber ohne PIN
        $this->kioskEmployee('off@example.de', enabled: false); // PIN, aber nicht freigeschaltet
        $inactive = $this->kioskEmployee('gone@example.de');
        $inactive->update(['is_active' => false]);

        $r = $this->kiosk('GET', '/employees')->assertStatus(200);

        $names = collect($r->json('employees'))->pluck('name')->all();
        $this->assertSame([$ready->name], $names);
        // Die Liste trägt Namen, sonst nichts — keine PIN, keine Mailadresse.
        $this->assertSame(['id', 'name'], array_keys($r->json('employees.0')));
    }

    /** Pick a name, enter the PIN, and the day starts — then ends. */
    public function test_kiosk_checks_in_and_out(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-02 07:30:00'));
        $employee = $this->kioskEmployee('kiosk@example.de');

        $this->kiosk('POST', '/stampings', ['employee_id' => $employee->id, 'pin' => '1234'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'checkin')
            ->assertJsonPath('name', $employee->name);

        $this->travelTo(Carbon::parse('2026-10-02 16:15:00'));
        $this->kiosk('POST', '/stampings', ['employee_id' => $employee->id, 'pin' => '1234'])
            ->assertStatus(200)->assertJsonPath('status', 'checkout');

        $log = \App\Models\UserLog::where('employee_id', $employee->id)->sole();
        $this->assertSame('07:30:00', substr((string) $log->timein, 0, 8));
        $this->assertSame('16:15:00', substr((string) $log->timeout, 0, 8));
        $this->assertSame(\App\Models\UserLog::SOURCE_KIOSK, $log->source, 'als ohne Karte erkennbar');
    }

    /** Checked in with the chip, out via the list — must find the same entry. */
    public function test_kiosk_checkout_closes_a_card_checkin(): void
    {
        $this->seed();
        $this->travelTo(Carbon::parse('2026-10-02 07:00:00'));
        $employee = Employee::where('email', 'max@example.de')->first();
        $employee->update(['kiosk_enabled' => true, 'kiosk_pin' => '4321']);

        $this->get('/getdata.php?device_token=a1b2c3d4e5f60718&card_uid=deadbeef')->assertStatus(200);

        $this->travelTo(Carbon::parse('2026-10-02 17:00:00'));
        $this->kiosk('POST', '/stampings', ['employee_id' => $employee->id, 'pin' => '4321'])
            ->assertStatus(200)->assertJsonPath('status', 'checkout');

        $log = \App\Models\UserLog::where('employee_id', $employee->id)->sole();
        $this->assertSame('17:00:00', substr((string) $log->timeout, 0, 8));
        $this->assertSame(\App\Models\UserLog::SOURCE_CARD, $log->source, 'begonnen hat sie die Karte');
    }

    /**
     * Every way of not being allowed answers the same, so the device cannot be
     * used to find out who has a PIN.
     *
     * @dataProvider kioskRefusalCases
     */
    public function test_kiosk_refuses_without_telling_why(string $case): void
    {
        $this->seed();

        $employee = match ($case) {
            'falsche PIN' => $this->kioskEmployee('a@example.de'),
            'nicht freigeschaltet' => $this->kioskEmployee('b@example.de', enabled: false),
            'keine PIN gesetzt' => tap($this->makeEmployee(Employee::ROLE_EMPLOYEE, 'c@example.de'),
                fn ($e) => $e->update(['kiosk_enabled' => true])),
            'inaktiv' => tap($this->kioskEmployee('d@example.de'),
                fn ($e) => $e->update(['is_active' => false])),
        };
        $pin = $case === 'falsche PIN' ? '9999' : '1234';

        $r = $this->kiosk('POST', '/stampings', ['employee_id' => $employee->id, 'pin' => $pin]);

        $r->assertStatus(403)->assertJsonPath('error', 'PIN falsch');
        $this->assertSame(0, \App\Models\UserLog::where('employee_id', $employee->id)->count());
    }

    public static function kioskRefusalCases(): array
    {
        return [
            'falsche PIN' => ['falsche PIN'],
            'nicht freigeschaltet' => ['nicht freigeschaltet'],
            'keine PIN gesetzt' => ['keine PIN gesetzt'],
            'inaktiv' => ['inaktiv'],
        ];
    }

    /** Guessing a four-digit PIN must not be worth trying. */
    public function test_kiosk_locks_out_after_repeated_wrong_pins(): void
    {
        $this->seed();
        $employee = $this->kioskEmployee('brute@example.de');

        for ($i = 0; $i < 5; $i++) {
            $this->kiosk('POST', '/stampings', ['employee_id' => $employee->id, 'pin' => '0000'])
                ->assertStatus(403);
        }

        // Auch die richtige PIN kommt jetzt nicht mehr durch.
        $this->kiosk('POST', '/stampings', ['employee_id' => $employee->id, 'pin' => '1234'])
            ->assertStatus(429);
        $this->assertSame(0, \App\Models\UserLog::where('employee_id', $employee->id)->count());
    }

    /** No device token, no list and no stamping. */
    public function test_kiosk_needs_a_device_token(): void
    {
        $this->seed();
        $employee = $this->kioskEmployee('tok@example.de');

        $this->json('GET', '/api/v1/kiosk/employees')->assertStatus(401);
        $this->json('POST', '/api/v1/kiosk/stampings',
            ['employee_id' => $employee->id, 'pin' => '1234'])->assertStatus(401);
        $this->kiosk('POST', '/stampings',
            ['employee_id' => $employee->id, 'pin' => '1234'], token: 'ffffffffffffffff')
            ->assertStatus(401);
    }

    /** The PIN is stored hashed, never in the clear. */
    public function test_kiosk_pin_is_hashed(): void
    {
        $employee = $this->kioskEmployee('hash@example.de', pin: '5678');

        $this->assertNotSame('5678', $employee->kiosk_pin);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('5678', $employee->kiosk_pin));
        $this->assertArrayNotHasKey('kiosk_pin', $employee->toArray(), 'nicht in Ausgaben');
    }

    /**
     * @dataProvider dayFormatCases
     */
    public function test_day_counts_render_without_noise(float $days, string $expected): void
    {
        $this->assertSame($expected, Absence::formatDays($days));
    }

    public static function dayFormatCases(): array
    {
        return [
            'glatt' => [30.0, '30'],
            'halber Tag' => [4.5, '4,5'],
            'null' => [0.0, '0'],
            'zweistellig glatt' => [50.0, '50'],
            'dreistellig glatt' => [100.0, '100'],
        ];
    }

    /**
     * While today is still running, the open stamping counts up to "now" and the
     * expected time is capped at it — so the day never looks like a shortfall.
     */
    public function test_running_day_counts_open_stamping_and_never_shows_a_shortfall(): void
    {
        // 2026-06-08 is a Monday; freeze midday so the assertions are deterministic.
        $this->travelTo(Carbon::parse('2026-06-08 12:00:00'));

        $employee = $this->makeEmployee();
        $employee->contracts()->create([
            'valid_from' => '2024-01-01',
            'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8,
            'workdays' => [1, 2, 3, 4, 5],
        ]);
        $employee->cards()->create([
            'card_uid' => 'BEEF0004', 'username' => $employee->name, 'add_card' => 1,
            'device_dep' => 'Buero', 'user_date' => '2026-06-01',
        ]);
        // Checked in at 08:00, no checkout yet.
        UserLog::create([
            'employee_id' => $employee->id, 'card_uid' => 'BEEF0004',
            'device_uid' => 'x', 'device_dep' => 'Buero', 'checkindate' => '2026-06-08',
            'timein' => '08:00:00', 'timeout' => '00:00:00', 'card_out' => 0,
        ]);

        $service = app(WorktimeService::class);

        // Midday: 4 h delivered, Soll auf diese 4 h begrenzt -> kein Minus.
        $wd = $service->recalculateDay($employee, Carbon::parse('2026-06-08'));
        $this->assertSame(240, $wd->gross_minutes);
        $this->assertSame(240, $wd->worked_minutes);
        $this->assertSame(240, $wd->expected_minutes);
        $this->assertSame(0, $wd->balance_minutes);

        // Abends noch eingestempelt: 9:30 Anwesenheit, 30 min Pause (auf 9:00
        // gekappt) -> 9:00 netto, volles Soll greift wieder, +1:00 Saldo.
        $this->travelTo(Carbon::parse('2026-06-08 17:30:00'));
        $wd = $service->recalculateDay($employee, Carbon::parse('2026-06-08'));
        $this->assertSame(540, $wd->worked_minutes);
        $this->assertSame(480, $wd->expected_minutes);
        $this->assertSame(60, $wd->balance_minutes);

        // Am Folgetag zählt die vergessene Stempelung nicht mehr mit: der Tag
        // wächst nicht stillschweigend weiter.
        $this->travelTo(Carbon::parse('2026-06-09 09:00:00'));
        $wd = $service->recalculateDay($employee, Carbon::parse('2026-06-08'));
        $this->assertSame(0, $wd->gross_minutes);
        $this->assertSame(-480, $wd->balance_minutes, 'offener Vortag verfällt, volles Soll schlägt durch');
    }

    public function test_contract_tolerance_overrides_the_global_default(): void
    {
        $employee = $this->makeEmployee();
        $employee->contracts()->create([
            'valid_from' => '2024-01-01',
            'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8,
            'workdays' => [1, 2, 3, 4, 5],
            'balance_tolerance_minutes' => 20,
        ]);
        $employee->cards()->create([
            'card_uid' => 'BEEF0003', 'username' => $employee->name, 'add_card' => 1,
            'device_dep' => 'Buero', 'user_date' => '2026-06-01',
        ]);
        // 08:00-16:44 = 524 gross, -30 Pause = 494 netto, Soll 480 -> +14 Saldo.
        UserLog::create([
            'employee_id' => $employee->id, 'card_uid' => 'BEEF0003',
            'device_uid' => 'x', 'device_dep' => 'Buero', 'checkindate' => '2026-06-08',
            'timein' => '08:00:00', 'timeout' => '16:44:00', 'card_out' => 1,
        ]);

        $wd = app(WorktimeService::class)->recalculateDay($employee, Carbon::parse('2026-06-08'));

        // Unter der Vertragstoleranz von 20 -> zählt nicht, Rohwert bleibt sichtbar.
        $this->assertSame(14, $wd->raw_balance_minutes);
        $this->assertSame(0, $wd->balance_minutes);
        $this->assertSame(0, $employee->fresh()->overtimeBalanceMinutes());
    }

    public function test_contract_break_rules_override_the_global_default(): void
    {
        $employee = $this->makeEmployee();
        $employee->contracts()->create([
            'valid_from' => '2024-01-01',
            'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8,
            'workdays' => [1, 2, 3, 4, 5],
            'break_rules' => [['from_minutes' => 240, 'minutes' => 60]],
        ]);
        $employee->cards()->create([
            'card_uid' => 'BEEF0001', 'username' => $employee->name, 'add_card' => 1,
            'device_dep' => 'Buero', 'user_date' => '2026-06-01',
        ]);
        UserLog::create([
            'employee_id' => $employee->id, 'card_uid' => 'BEEF0001',
            'device_uid' => 'x', 'device_dep' => 'Buero', 'checkindate' => '2026-06-08',
            'timein' => '08:00:00', 'timeout' => '16:00:00', 'card_out' => 1,
        ]);

        // The contract's own staircase wins: 8 h stamped - 60 min = 420 net.
        $wd = app(WorktimeService::class)->recalculateDay($employee, Carbon::parse('2026-06-08'));
        $this->assertSame(480, $wd->gross_minutes);
        $this->assertSame(60, $wd->break_minutes);
        $this->assertSame(420, $wd->worked_minutes);
    }

    public function test_stamped_out_lunch_is_not_deducted_twice(): void
    {
        $employee = $this->makeEmployee();
        $employee->contracts()->create([
            'valid_from' => '2024-01-01',
            'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8,
            'workdays' => [1, 2, 3, 4, 5],
        ]);
        $employee->cards()->create([
            'card_uid' => 'BEEF0002', 'username' => $employee->name, 'add_card' => 1,
            'device_dep' => 'Buero', 'user_date' => '2026-06-01',
        ]);
        // 08:00-12:00 and 12:30-17:00 -> 8:30 present, 30 min stamped out.
        foreach ([['08:00:00', '12:00:00'], ['12:30:00', '17:00:00']] as [$in, $out]) {
            UserLog::create([
                'employee_id' => $employee->id, 'card_uid' => 'BEEF0002',
                'device_uid' => 'x', 'device_dep' => 'Buero', 'checkindate' => '2026-06-08',
                'timein' => $in, 'timeout' => $out, 'card_out' => 1,
            ]);
        }

        $wd = app(WorktimeService::class)->recalculateDay($employee, Carbon::parse('2026-06-08'));
        $this->assertSame(510, $wd->gross_minutes);
        $this->assertSame(0, $wd->break_minutes, 'stamped lunch already covers the statutory break');
        $this->assertSame(510, $wd->worked_minutes);
    }

    public function test_chip_reassignment_keeps_history_with_original_employee(): void
    {
        $service = app(WorktimeService::class);

        $alice = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'alice@example.de');
        $bob = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'bob@example.de');

        // One physical card, now (currently) held by Bob after a handover.
        $bob->cards()->create([
            'card_uid' => 'CAFE0001', 'username' => $bob->name, 'add_card' => 1,
            'device_dep' => 'Buero', 'user_date' => '2024-01-01',
        ]);

        // A stamping from Alice's era (stamped to her at check-in: 8h) ...
        UserLog::create([
            'employee_id' => $alice->id, 'card_uid' => 'CAFE0001',
            'device_uid' => 'x', 'device_dep' => 'Buero', 'checkindate' => '2022-05-10',
            'timein' => '08:00:00', 'timeout' => '16:00:00', 'card_out' => 1,
        ]);
        // ... and one from Bob's era on the same physical card (4h).
        UserLog::create([
            'employee_id' => $bob->id, 'card_uid' => 'CAFE0001',
            'device_uid' => 'x', 'device_dep' => 'Buero', 'checkindate' => '2024-05-10',
            'timein' => '08:00:00', 'timeout' => '12:00:00', 'card_out' => 1,
        ]);

        // Alice keeps her old day; Bob does NOT inherit it despite now holding the
        // card. 8 h stamped minus the 30 min statutory break = 450 net.
        $this->assertSame(450, $service->workedMinutes($alice, Carbon::parse('2022-05-10')));
        $this->assertSame(0, $service->workedMinutes($bob, Carbon::parse('2022-05-10')));

        // Bob's own day stays his; Alice has nothing there.
        $this->assertSame(240, $service->workedMinutes($bob, Carbon::parse('2024-05-10')));
        $this->assertSame(0, $service->workedMinutes($alice, Carbon::parse('2024-05-10')));
    }

    public function test_days_without_contract_build_no_balance(): void
    {
        $employee = $this->makeEmployee(); // no contract
        $employee->cards()->create([
            'card_uid' => 'CC11DD22', 'username' => $employee->name, 'add_card' => 1,
            'device_dep' => 'Buero', 'user_date' => '2026-06-01',
        ]);
        UserLog::create([
            'employee_id' => $employee->id, 'card_uid' => 'CC11DD22',
            'device_uid' => 'x', 'device_dep' => 'Buero', 'checkindate' => '2026-06-08',
            'timein' => '08:00:00', 'timeout' => '16:00:00', 'card_out' => 1,
        ]);

        $service = app(WorktimeService::class);

        // Worked day without a contract: Ist recorded (net of the global break
        // rule), but no Soll/Saldo.
        $wd = $service->recalculateDay($employee, Carbon::parse('2026-06-08'));
        $this->assertNotNull($wd);
        $this->assertSame(450, $wd->worked_minutes);
        $this->assertSame(0, $wd->expected_minutes);
        $this->assertSame(0, $wd->balance_minutes);
        $this->assertSame(0, $employee->fresh()->overtimeBalanceMinutes());

        // Empty day: no ledger row at all.
        $this->assertNull($service->recalculateDay($employee, Carbon::parse('2026-06-07')));
    }

    public function test_tracking_start_excludes_earlier_days(): void
    {
        $employee = $this->makeEmployee();
        $employee->contracts()->create([
            'valid_from' => '1990-01-01', 'worktime_model' => Contract::MODEL_DAILY,
            'target_hours' => 8, 'workdays' => [1, 2, 3, 4, 5],
        ]);
        \App\Models\Setting::put('tracking_start', '2026-06-01');

        $service = app(WorktimeService::class);

        // Workday before go-live → no row at all (contract goes back to 1990).
        $this->assertNull($service->recalculateDay($employee, Carbon::parse('2026-05-20')));

        // Workday after go-live with no work → counts as -Soll.
        $after = $service->recalculateDay($employee, Carbon::parse('2026-06-08'));
        $this->assertNotNull($after);
        $this->assertSame(-480, $after->balance_minutes);

        // "Saldo gesamt" only sums from the go-live date.
        $this->assertSame(-480, $employee->fresh()->overtimeBalanceMinutes());
    }

    public function test_absence_request_can_be_approved_by_hr(): void
    {
        $hr = $this->makeEmployee(Employee::ROLE_HR, 'hr@example.de');
        $employee = $this->makeEmployee(Employee::ROLE_EMPLOYEE, 'worker@example.de');
        $employee->contracts()->create([
            'valid_from' => '2024-01-01', 'worktime_model' => Contract::MODEL_TRACKING,
        ]);

        $absence = $employee->absences()->create([
            'type' => Absence::TYPE_VACATION, 'start_date' => '2026-07-01',
            'end_date' => '2026-07-03', 'status' => Absence::STATUS_PENDING,
        ]);

        \Livewire\Livewire::actingAs($hr)
            ->test(\App\Filament\Resources\AbsenceResource\Pages\ListAbsences::class)
            ->callTableAction('approve', $absence);

        $absence->refresh();
        $this->assertSame(Absence::STATUS_APPROVED, $absence->status);
        $this->assertSame($hr->id, $absence->approver_id);

        // A decision can be revised: an already-approved request can be rejected.
        \Livewire\Livewire::actingAs($hr)
            ->test(\App\Filament\Resources\AbsenceResource\Pages\ListAbsences::class)
            ->callTableAction('reject', $absence, data: ['decision_note' => 'Doch nicht']);

        $absence->refresh();
        $this->assertSame(Absence::STATUS_REJECTED, $absence->status);
        $this->assertSame('Doch nicht', $absence->decision_note);
    }
}
