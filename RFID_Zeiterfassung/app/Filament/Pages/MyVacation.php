<?php

namespace App\Filament\Pages;

use App\Models\Absence;
use App\Models\Employee;
use App\Models\VacationNotice;
use App\Services\VacationNotifier;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Was vom eigenen Urlaub noch offen ist — und die Bestätigung, es gelesen zu
 * haben.
 *
 * Diese Seite ist der sichtbare Teil der Mitwirkungsobliegenheit: der Betrieb
 * muss die Beschäftigten auffordern, ihren Urlaub zu nehmen, und über den
 * drohenden Verfall belehren. Ohne diesen Nachweis verfällt der gesetzliche
 * Urlaub nicht (Rechtsprechung zu § 7 Abs. 3 BUrlG) — die Bestätigung hier ist
 * also kein Formalismus, sondern das, was einen Verfall erst zulässig macht.
 *
 * Bewusst für alle und nicht nur für die Verwaltung: belehrt werden müssen die
 * Beschäftigten, und bestätigen können nur sie selbst.
 */
class MyVacation extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-sun';

    protected static ?string $navigationGroup = 'Zeiterfassung';

    protected static ?string $navigationLabel = 'Mein Urlaub';

    protected static ?string $title = 'Mein Urlaub';

    protected static ?int $navigationSort = 5;

    protected static string $view = 'filament.pages.vacation-notice';

    public function getYear(): int
    {
        return (int) now()->year;
    }

    public function getEmployee(): ?Employee
    {
        return auth()->user();
    }

    /**
     * Die Belehrung zum laufenden Jahr, bei Bedarf frisch erstellt.
     *
     * Erzeugt wird sie beim Aufruf: die Seite selbst ist die Aufforderung, und
     * der Zeitpunkt des Aufrufs ist der Zeitpunkt, zu dem belehrt wurde.
     */
    public function getNotice(): ?VacationNotice
    {
        $employee = $this->getEmployee();
        if (! $employee) {
            return null;
        }

        return app(VacationNotifier::class)->noticeFor($employee, $this->getYear());
    }

    /** Aufschlüsselung für die Anzeige: woher die offenen Tage kommen. */
    public function getBreakdown(): array
    {
        $employee = $this->getEmployee();
        if (! $employee) {
            return [];
        }

        $year = $this->getYear();
        $entitlement = $employee->vacationEntitlement($year);
        if ($entitlement === null) {
            return [];
        }

        $carry = $employee->vacationCarryoverSplit($year, Carbon::now());

        return [
            'entitlement' => $entitlement,
            'carry_total' => $carry->total(),
            'carry_statutory' => $carry->statutory,
            'carry_extra' => $carry->extra,
            'taken' => $employee->vacationTaken($year),
            'available' => $employee->vacationAvailable($year, Carbon::now()),
        ];
    }

    public function acknowledge(): void
    {
        $notice = $this->getNotice();
        if (! $notice) {
            return;
        }

        $notice->acknowledge();

        Notification::make()
            ->title('Kenntnisnahme festgehalten')
            ->body('Vermerkt am '.$notice->acknowledged_at->format('d.m.Y, H:i').' Uhr.')
            ->success()
            ->send();
    }

    /** Kurzfassung für die Anzeige, damit die Blade-Datei schlank bleibt. */
    public function formatDays(float $days): string
    {
        return Absence::formatDays($days);
    }
}
