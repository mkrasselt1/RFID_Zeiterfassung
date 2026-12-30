<?php

namespace App\Models;

use Carbon\Carbon;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\HasApiTokens;

/**
 * The central identity: logs into the panel and owns cards, contracts, the
 * work-day ledger and absence requests. Replaces Admin as the auth model.
 */
class Employee extends Authenticatable implements FilamentUser, HasName
{
    use HasApiTokens;
    use Notifiable;

    public const ROLE_EMPLOYEE = 'employee';
    public const ROLE_SUPERVISOR = 'supervisor';
    public const ROLE_HR = 'hr';
    public const ROLE_ADMIN = 'admin';

    protected $fillable = [
        'name', 'email', 'password', 'personnel_number', 'role',
        'supervisor_id', 'is_active', 'gender', 'calendar_id',
        'kiosk_enabled', 'kiosk_pin',
    ];

    protected $hidden = ['password', 'remember_token', 'kiosk_pin'];

    protected $casts = [
        'is_active' => 'boolean',
        'password' => 'hashed',
        'kiosk_enabled' => 'boolean',
        // Wie das Passwort: gehasht abgelegt, nie im Klartext.
        'kiosk_pin' => 'hashed',
    ];

    /**
     * Darf diese Person ohne Karte stempeln — Name am Drehrad wählen, PIN
     * eingeben?
     *
     * Beides muss stimmen: freigeschaltet *und* eine PIN gesetzt. Eine
     * Freigabe ohne PIN wäre eine Namensliste, an der jeder für jeden
     * stempeln kann.
     */
    public function canStampWithoutCard(): bool
    {
        return $this->kiosk_enabled
            && $this->is_active
            && filled($this->kiosk_pin);
    }

    // --- Relations -------------------------------------------------------

    public function cards(): HasMany
    {
        return $this->hasMany(Cardholder::class, 'employee_id');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function absences(): HasMany
    {
        return $this->hasMany(Absence::class);
    }

    public function workDays(): HasMany
    {
        return $this->hasMany(WorkDay::class);
    }

    public function balanceAdjustments(): HasMany
    {
        return $this->hasMany(BalanceAdjustment::class);
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'supervisor_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(Employee::class, 'supervisor_id');
    }

    // --- Roles -----------------------------------------------------------

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isHr(): bool
    {
        return $this->role === self::ROLE_HR;
    }

    public function isSupervisor(): bool
    {
        return $this->role === self::ROLE_SUPERVISOR;
    }

    /** Admin or HR — the roles that manage people and approve absences. */
    public function canManagePeople(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_HR], true);
    }

    // --- Domain helpers --------------------------------------------------

    public function activeContractOn(Carbon|string $date): ?Contract
    {
        $date = $date instanceof Carbon ? $date->toDateString() : $date;

        return $this->contracts()
            ->whereDate('valid_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date);
            })
            ->orderByDesc('valid_from')
            ->first();
    }

    /**
     * Contracted vacation days for a year, or null when none is on file.
     *
     * Maßgeblich ist der zuletzt im Jahr gültige Vertrag — ein Stichtag mitten
     * im Jahr würde jeden übersehen, der später eintritt oder früher geht.
     * `null` heißt "nicht gepflegt" und ist bewusst nicht 0: daraus einen
     * Anspruch von null Tagen zu machen, ließe den Resturlaub ins Minus laufen.
     */
    public function vacationEntitlement(int $year): ?float
    {
        $contract = $this->contractForVacationYear($year);

        return $contract?->vacation_days_per_year === null
            ? null
            : (float) $contract->vacation_days_per_year;
    }

    /** Der für ein Urlaubsjahr maßgebliche Vertrag: der zuletzt im Jahr gültige. */
    public function contractForVacationYear(int $year): ?Contract
    {
        return $this->contracts()
            ->whereDate('valid_from', '<=', Carbon::create($year, 12, 31)->toDateString())
            ->where(function ($q) use ($year) {
                $q->whereNull('valid_to')
                    ->orWhereDate('valid_to', '>=', Carbon::create($year, 1, 1)->toDateString());
            })
            ->orderByDesc('valid_from')
            ->first();
    }

    /** Approved vacation days taken in a year, optionally only up to a cut-off. */
    public function vacationTaken(int $year, ?Carbon $until = null): float
    {
        return $this->countAbsenceDays(Absence::TYPE_VACATION, $year, $until);
    }

    /**
     * Approved days of one absence type within a year, up to `$until` if given.
     *
     * Gezählt wird das Fenster, nicht der Antrag: ein Urlaub über den Stichtag
     * oder den Jahreswechsel hinaus zählt nur mit den Tagen, die hineinfallen.
     * Deshalb werden alle Anträge geholt, die sich mit dem Fenster überschneiden
     * — ein Filter auf das Startdatum verlöre den, der im Vorjahr beginnt.
     *
     * dayCount() fragt den Mitarbeiter nach seinen Arbeitstagen — der steht hier
     * schon fest, also wird er gesetzt statt pro Antrag nachgeladen.
     */
    protected function countAbsenceDays(string $type, int $year, ?Carbon $until = null): float
    {
        $from = Carbon::create($year, 1, 1)->startOfDay();
        $to = Carbon::create($year, 12, 31)->startOfDay();
        if ($until && $until->copy()->startOfDay()->lt($to)) {
            $to = $until->copy()->startOfDay();
        }
        if ($to->lt($from)) {
            return 0.0;
        }

        return $this->absences()
            ->approved()
            ->where('type', $type)
            ->whereDate('start_date', '<=', $to->toDateString())
            ->whereDate('end_date', '>=', $from->toDateString())
            ->get()
            ->sum(fn (Absence $a) => $a->setRelation('employee', $this)->dayCount($from, $to));
    }

    /** Remaining vacation days of that year alone, without any carry-over. */
    public function vacationBalance(int $year, ?Carbon $until = null): ?float
    {
        $entitlement = $this->vacationEntitlement($year);

        return $entitlement === null ? null : $entitlement - $this->vacationTaken($year, $until);
    }

    /**
     * Unused vacation days carried into `$year` from the years before it.
     *
     * Bis hierhin fielen sie lautlos weg: am 1. Januar stand wieder der volle
     * Jahresanspruch, und was im Vorjahr offen blieb, war nirgends vermerkt.
     *
     * **Hier wird noch nichts verfallen gelassen.** Ob und wann Resturlaub
     * verfällt, hängt nach der Rechtsprechung zu § 7 Abs. 3 BUrlG nicht an
     * einem Datum, sondern daran, ob der Betrieb aufgefordert und über den
     * drohenden Verfall belehrt hat. Ein Verfall nach Kalender wäre also
     * falsch — er würde Ansprüche löschen, die noch bestehen. Diese Zahl zeigt
     * deshalb den rohen Übertrag; eine Verfallsregel kommt getrennt und
     * ausdrücklich.
     *
     * Gerechnet wird ab dem Jahr, in dem die Zeiterfassung scharf geschaltet
     * wurde (Einstellung „Zeiterfassung aktiv ab"), sonst ab dem ersten
     * Vertrag. Ohne diese Untergrenze liefe die Rechnung in Altjahre, in denen
     * zwar ein Anspruch bestand, aber kein genommener Urlaub erfasst ist — und
     * jedes dieser Jahre schlüge mit dem vollen Anspruch zu Buche.
     */
    public function vacationCarryover(int $year, ?Carbon $asOf = null): float
    {
        return \App\Services\VacationAccount::carriedInto($this, $year, $asOf)->total();
    }

    /** Der Übertrag getrennt nach gesetzlichem Anspruch und Mehrurlaub. */
    public function vacationCarryoverSplit(int $year, ?Carbon $asOf = null): \App\Services\VacationAccount
    {
        return \App\Services\VacationAccount::carriedInto($this, $year, $asOf);
    }

    /**
     * Vacation still available in `$year`: carry-over plus this year's balance.
     * Null when no entitlement is on file for the year.
     */
    public function vacationAvailable(int $year, ?Carbon $until = null): ?float
    {
        $balance = $this->vacationBalance($year, $until);

        return $balance === null ? null : $balance + $this->vacationCarryover($year, $until);
    }

    /**
     * Das erste Jahr, das in den Übertrag eingeht — Go-Live, sonst der erste
     * Vertrag, je nachdem was später liegt.
     */
    public function vacationFirstYear(): ?int
    {
        $firstContract = $this->contracts()->orderBy('valid_from')->value('valid_from');
        if ($firstContract === null) {
            return null;
        }

        $year = (int) substr((string) $firstContract, 0, 4);

        if ($start = Setting::get('tracking_start')) {
            $year = max($year, (int) substr((string) $start, 0, 4));
        }

        return $year;
    }

    public function vacationNotices(): HasMany
    {
        return $this->hasMany(VacationNotice::class);
    }

    /** Die Belehrung über den Resturlaub für ein Jahr, falls es eine gibt. */
    public function vacationNoticeFor(int $year): ?VacationNotice
    {
        return $this->vacationNotices()->where('year', $year)->first();
    }

    /** Approved special-leave days taken in a year (does not draw from vacation). */
    public function specialLeaveTaken(int $year, ?Carbon $until = null): float
    {
        return $this->countAbsenceDays(Absence::TYPE_SPECIAL, $year, $until);
    }

    /**
     * Net overtime in minutes: the ledger (from the go-live cut-off, if set)
     * plus any manual corrections booked alongside it.
     */
    public function overtimeBalanceMinutes(?Carbon $until = null): int
    {
        $start = Setting::get('tracking_start');

        $ledger = $this->workDays()
            ->when($start, fn ($q) => $q->where('work_date', '>=', $start))
            ->when($until, fn ($q) => $q->whereDate('work_date', '<=', $until->toDateString()))
            ->sum('balance_minutes');

        return (int) $ledger + $this->balanceAdjustmentMinutes(null, $until);
    }

    /**
     * Manual corrections within an optional date window (inclusive).
     *
     * Der Go-Live-Stichtag gilt hier nicht: eine Korrektur wird bewusst zu
     * ihrem Datum gebucht und soll nicht davon abhängen, ob die Stempeluhren
     * damals schon liefen — genau dafür ist sie da.
     */
    public function balanceAdjustmentMinutes(?Carbon $from = null, ?Carbon $until = null): int
    {
        // whereDate, nicht where: effective_date trägt den date-Cast und landet
        // als "2026-12-31 00:00:00" in der Spalte — ein String-Vergleich gegen
        // "2026-12-31" verlöre ausgerechnet den Stichtag selbst.
        return (int) $this->balanceAdjustments()
            ->when($from, fn ($q) => $q->whereDate('effective_date', '>=', $from->toDateString()))
            ->when($until, fn ($q) => $q->whereDate('effective_date', '<=', $until->toDateString()))
            ->sum('minutes');
    }

    // --- Filament --------------------------------------------------------

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_active;
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }
}
