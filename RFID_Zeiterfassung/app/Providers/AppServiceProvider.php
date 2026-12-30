<?php

namespace App\Providers;

use App\Models\Setting;
use App\Services\CalendarSync\CalendarEventSource;
use App\Services\CalendarSync\CalendarSyncLoader;
use App\Services\CalendarSync\CalendarWriter;
use App\Services\CalendarSync\GoogleCalendarEventSource;
use App\Services\CalendarSync\GoogleCalendarWriter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Der Kalender-Abgleich hängt an zwei Schnittstellen statt direkt an
        // Google: lesend `CalendarEventSource`, schreibend `CalendarWriter`.
        // Nur so ist die Funktion ohne Netz prüfbar — ein Test tauscht hier die
        // echte Anbindung gegen eine, die Termine aus der Hand liefert
        // beziehungsweise Schreibzugriffe nur mitschreibt.
        $this->app->bind(CalendarEventSource::class, fn () => GoogleCalendarEventSource::make());
        $this->app->bind(CalendarWriter::class, fn () => GoogleCalendarWriter::make());
        $this->app->bind(CalendarSyncLoader::class, fn () => CalendarSyncLoader::make());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Run the whole app in the configured local timezone. Attendance times
        // are stored and shown in this zone (matching the legacy data, which is
        // local — NOT UTC), so no conversion happens on display.
        try {
            if (Schema::hasTable('settings')) {
                $tz = Setting::get('timezone', 'Europe/Berlin');
                config(['app.timezone' => $tz]);
                date_default_timezone_set($tz);
            }
        } catch (\Throwable $e) {
            // Database not ready (e.g. during migration) — keep the default.
        }
    }
}
