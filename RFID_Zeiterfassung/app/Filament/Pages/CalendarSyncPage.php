<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\ManagerOnly;
use App\Models\Employee;
use App\Models\Setting;
use App\Services\CalendarSync\CalendarSyncApplier;
use App\Services\CalendarSync\CalendarSyncLoader;
use App\Services\CalendarSync\CalendarWriter;
use App\Services\CalendarSync\SyncRow;
use App\Services\WorktimeService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Abgleich zwischen Zeiterfassung und Google Kalender — von Hand, Zeile für
 * Zeile.
 *
 * Die Kalender-Anbindung war bis hierhin eine Einbahnstraße: beim Einstempeln
 * entsteht ein Termin, beim Ausstempeln wird er verlängert, die Termin-ID landet
 * in der Stempelung. Was danach *im Kalender* geschieht — verschieben,
 * verlängern, löschen —, erfuhr die Zeiterfassung nie, und eine nachträglich
 * korrigierte Stempelzeit blieb im Kalender unsichtbar. Beide Seiten liefen
 * auseinander, ohne dass es jemandem auffiel.
 *
 * Diese Seite stellt beide Stände nebeneinander und überlässt die Entscheidung
 * dem Menschen: je Zeile nach links übernehmen, nach rechts übernehmen oder
 * nichts tun. Von selbst passiert nichts, und zwar aus einem fachlichen Grund —
 * die Zeiterfassung ist der führende Beleg für Arbeitszeit. Was aus dem Kalender
 * nach links wandert, verändert einen Nachweis und läuft deshalb durch das
 * bestehende Änderungsprotokoll, mit einem Grund, der den Termin benennt.
 *
 * Bewusst *kein* Hintergrundlauf und keine Automatik: ein Dienst, der nachts
 * Stempelzeiten aus Kalenderterminen zieht, würde genau die Beweiskraft
 * aufweichen, für die eine Zeiterfassung da ist.
 */
class CalendarSyncPage extends Page implements HasForms
{
    use InteractsWithForms;
    use ManagerOnly;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?string $navigationGroup = 'Zeiterfassung';

    protected static ?string $navigationLabel = 'Kalender-Abgleich';

    protected static ?string $title = 'Kalender-Abgleich';

    protected static ?int $navigationSort = 5;

    protected static string $view = 'filament.pages.calendar-sync';

    public ?array $data = [];

    /** Die Zeilen des Laufs als reine Werte (siehe SyncRow::toState()). */
    public array $rows = [];

    /** Zeilenschlüssel => gewählte Richtung. */
    public array $decisions = [];

    /** Zeilen, die ein vorheriger Teillauf schon erledigt hat. */
    public array $applied = [];

    public bool $compared = false;

    public ?string $loadNote = null;

    /** Wo ein abgebrochener Ladelauf fortsetzt (Index in der Mitarbeiterliste). */
    public int $loadResumeAt = 0;

    /**
     * Zu welcher Auswahl der Fortsetzungspunkt gehört.
     *
     * Ohne das würde ein Klick auf „Fortsetzen" nach geändertem Zeitraum mitten
     * in der Mitarbeiterliste eines anderen Laufs weitermachen und beide Stände
     * vermischen — wie beim Arbeitszeitkonto, wo der gemerkte Fortschritt
     * ebenfalls am Zeitraum hängt.
     */
    public ?string $loadResumeFor = null;

    public function mount(): void
    {
        $this->form->fill([
            'employee_id' => null,
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->toDateString(),
            'show_in_sync' => false,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Select::make('employee_id')
                ->label('Mitarbeiter')
                ->placeholder('Alle mit Kalender')
                ->options(fn () => Employee::orderBy('name')->pluck('name', 'id'))
                ->searchable()
                ->helperText('Leer lassen vergleicht alle — das kostet je Mitarbeiter mindestens '
                    .'eine Anfrage an Google und läuft bei großen Zeiträumen in Abschnitten.'),
            DatePicker::make('from')->label('Von')->required(),
            DatePicker::make('to')->label('Bis')->required(),
            Toggle::make('show_in_sync')
                ->label('Übereinstimmungen mitzeigen')
                ->helperText('Sonst stehen hier nur die Abweichungen.'),
        ])->columns(4)->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('compare')
                ->label(fn () => $this->loadResumeAt > 0 ? 'Vergleich fortsetzen' : 'Vergleichen')
                ->icon('heroicon-o-magnifying-glass')
                ->action('compare'),
            Action::make('applySelected')
                ->label('Ausgewähltes übernehmen')
                ->icon('heroicon-o-check')
                ->color('warning')
                ->visible(fn () => $this->pendingDecisions() > 0)
                ->requiresConfirmation()
                ->modalHeading('Ausgewählte Zeilen übernehmen')
                ->modalDescription(fn () => $this->pendingDecisions().' Zeile(n) werden übernommen. '
                    .'Änderungen an Stempelungen landen im Änderungsprotokoll; Änderungen am '
                    .'Kalender lassen sich von hier aus nicht zurücknehmen.')
                ->modalSubmitActionLabel('Übernehmen')
                ->action('applySelected'),
        ];
    }

    // --- Vergleichen ------------------------------------------------------

    /**
     * Baut die Gegenüberstellung auf.
     *
     * Reicht das Zeitbudget nicht, bleibt der Lauf stehen und merkt sich, bei
     * welchem Mitarbeiter — derselbe Weg wie bei der Neuberechnung des
     * Arbeitszeitkontos. Die bis dahin gefundenen Zeilen bleiben stehen und
     * werden beim Fortsetzen ergänzt, statt verworfen.
     */
    public function compare(): void
    {
        $from = Carbon::parse($this->data['from'] ?? now()->startOfMonth());
        $to = Carbon::parse($this->data['to'] ?? now());

        if ($to->lt($from)) {
            Notification::make()->title('„Bis" liegt vor „Von".')->danger()->send();

            return;
        }

        $employees = $this->employeesToCompare();

        $selection = md5(implode('|', [
            (string) ($this->data['employee_id'] ?? ''), $from->toDateString(), $to->toDateString(),
        ]));
        if ($selection !== $this->loadResumeFor) {
            $this->loadResumeAt = 0;
            $this->loadResumeFor = $selection;
        }

        if ($this->loadResumeAt === 0) {
            $this->rows = [];
            $this->decisions = [];
            $this->applied = [];
        }

        $result = app(CalendarSyncLoader::class)->load(
            $employees,
            $from,
            $to,
            budgetSeconds: 12.0,
            resumeAt: $this->loadResumeAt,
        );

        foreach ($result['rows'] as $row) {
            $this->rows[] = $row->toState();
        }
        $this->compared = true;
        $this->loadResumeAt = $result['done'] ? 0 : $result['next'];

        $notes = [];
        if ($result['without_calendar'] > 0) {
            $notes[] = $result['without_calendar'].' Mitarbeiter mit Stempelungen, aber ohne '
                .'hinterlegten Kalender — für sie gibt es nichts zu vergleichen.';
        }
        foreach ($result['errors'] as $error) {
            $notes[] = 'Kalender nicht lesbar — '.$error;
        }
        $this->loadNote = $notes === [] ? null : implode(' ', $notes);

        if ($result['errors'] !== []) {
            Notification::make()
                ->title('Ein Kalender konnte nicht gelesen werden')
                ->body('Die betroffenen Mitarbeiter fehlen in der Gegenüberstellung. Sie werden '
                    .'bewusst nicht als „kein Termin vorhanden" angezeigt — sonst böte die Seite '
                    .'an, Termine anzulegen, die es längst gibt.')
                ->warning()
                ->persistent()
                ->send();
        }

        if (! $result['done']) {
            Notification::make()
                ->title('Teilweise verglichen')
                ->body($result['units_done'].' von '.$result['units_total'].' Mitarbeitern geladen. '
                    .'Nochmal auf „Vergleich fortsetzen" klicken — der Rest wird dort aufgenommen, '
                    .'wo es aufgehört hat.')
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()
            ->title($this->differenceCount() === 0 ? 'Keine Abweichungen gefunden' : 'Vergleich fertig')
            ->body($this->differenceCount().' Abweichung(en) bei '.count($this->rows).' verglichenen Vorgängen.')
            ->success()
            ->send();
    }

    /** @return Employee[] */
    private function employeesToCompare(): array
    {
        $id = $this->data['employee_id'] ?? null;

        return Employee::query()
            ->when($id, fn ($query) => $query->whereKey($id))
            ->orderBy('id')
            ->get()
            ->all();
    }

    // --- Übernehmen -------------------------------------------------------

    /**
     * Führt die gewählten Richtungen aus — gesammelt, aber einzeln.
     *
     * Gearbeitet wird auf den Werten, die der Mensch vor sich hatte, nicht auf
     * frisch geholten: sonst übernähme der Klick etwas anderes als das Gezeigte.
     * Eine Stempelung, die sich seit dem Vergleich geändert hat, wird deshalb
     * nicht überschrieben, sondern gemeldet.
     */
    public function applySelected(): void
    {
        $timezone = Setting::get('timezone', 'Europe/Berlin');

        $rows = [];
        $stale = 0;
        foreach ($this->rows as $state) {
            $row = SyncRow::fromState($state, $timezone);
            if ($row === null) {
                $stale++;

                continue;
            }
            $rows[] = $row;
        }

        $applier = new CalendarSyncApplier(
            app(CalendarWriter::class),
            app(WorktimeService::class),
            $timezone,
        );

        $result = $applier->apply($rows, $this->decisions, $this->applied, budgetSeconds: 15.0);
        $this->applied = $result['applied'];

        $ok = count(array_filter($result['results'], fn (array $r) => $r['ok']));
        $failed = array_filter($result['results'], fn (array $r) => ! $r['ok']);

        if ($ok > 0) {
            Notification::make()
                ->title($ok.' Zeile(n) übernommen')
                ->body('Änderungen an Stempelungen stehen mit Grund im Änderungsprotokoll.')
                ->success()
                ->send();
        }

        if ($stale > 0) {
            Notification::make()
                ->title($stale.' Zeile(n) übersprungen')
                ->body('Diese Stempelungen wurden seit dem Vergleich geändert oder gelöscht. '
                    .'Bitte neu vergleichen, bevor etwas übernommen wird.')
                ->warning()
                ->persistent()
                ->send();
        }

        foreach ($failed as $failure) {
            Notification::make()
                ->title('Nicht übernommen')
                ->body($failure['message'])
                ->danger()
                ->persistent()
                ->send();
        }

        if (! $result['done']) {
            Notification::make()
                ->title('Teilweise übernommen')
                ->body($result['pending'].' Zeile(n) stehen noch aus — das Zeitbudget der Seite war '
                    .'erschöpft. Nochmal auf „Ausgewähltes übernehmen" klicken; die erledigten '
                    .'Zeilen werden dabei nicht erneut angefasst.')
                ->warning()
                ->persistent()
                ->send();
        }
    }

    // --- Anzeige ----------------------------------------------------------

    /** Die Zeilen, die angezeigt werden sollen (Abweichungen, auf Wunsch alle). */
    public function visibleRows(): array
    {
        $showInSync = (bool) ($this->data['show_in_sync'] ?? false);

        return array_values(array_filter(
            $this->rows,
            fn (array $row) => $showInSync || $row['diff'] !== SyncRow::DIFF_IN_SYNC,
        ));
    }

    public function differenceCount(): int
    {
        return count(array_filter($this->rows, fn (array $r) => $r['diff'] !== SyncRow::DIFF_IN_SYNC));
    }

    public function pendingDecisions(): int
    {
        $count = 0;
        foreach ($this->decisions as $key => $direction) {
            if ($direction !== SyncRow::DIRECTION_NONE && ! ($this->applied[$key] ?? false)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Welche Richtungen eine angezeigte Zeile zulässt — die Zeile entscheidet,
     * nicht die Ansicht.
     *
     * Kommt fertig aus dem Vergleich (`SyncRow::toState()`); neu zu bestimmen
     * hieße, je Zeile die Stempelung aus der Datenbank zu holen, und das bei
     * jeder Darstellung. Dass die Zeile beim Übernehmen noch gilt, prüft der
     * Fingerabdruck in `SyncRow::fromState()` — dort, wo geschrieben wird.
     */
    public function allowedFor(array $state): array
    {
        if (is_array($state['allowed'] ?? null)) {
            return $state['allowed'];
        }

        return SyncRow::fromState($state, Setting::get('timezone', 'Europe/Berlin'))
            ?->allowedDirections() ?? [];
    }
}
