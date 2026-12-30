<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A work contract with a validity range and a pluggable expected-worktime model.
 */
class Contract extends Model
{
    public const MODEL_WEEKLY = 'weekly_hours';
    public const MODEL_MONTHLY = 'monthly_hours';
    public const MODEL_DAILY = 'daily_hours';
    public const MODEL_TRACKING = 'tracking_only';

    public const MODELS = [
        self::MODEL_WEEKLY => 'Stunden pro Woche',
        self::MODEL_MONTHLY => 'Stunden pro Monat',
        self::MODEL_DAILY => 'Stunden pro Arbeitstag',
        self::MODEL_TRACKING => 'Nur Erfassung (keine Sollzeit)',
    ];

    /** Statutory minimum breaks (ArbZG §4): >6 h → 30 min, >9 h → 45 min. */
    public const DEFAULT_BREAK_RULES = [
        ['from_minutes' => 360, 'minutes' => 30],
        ['from_minutes' => 540, 'minutes' => 45],
    ];

    /** Daily deviations below this many minutes don't accumulate. */
    public const DEFAULT_BALANCE_TOLERANCE = 5;

    /**
     * Verfall des übergesetzlichen Urlaubs. Nur für den Teil über dem
     * gesetzlichen Mindesturlaub — der verfällt nicht nach Kalender.
     */
    public const EXTRA_VACATION_NONE = 'none';

    public const EXTRA_VACATION_YEAR_END = 'year_end';

    public const EXTRA_VACATION_MARCH_31 = 'march_31';

    public const EXTRA_VACATION_RULES = [
        self::EXTRA_VACATION_NONE => 'Kein Verfall (Voreinstellung)',
        self::EXTRA_VACATION_YEAR_END => 'Verfällt zum 31.12.',
        self::EXTRA_VACATION_MARCH_31 => 'Verfällt zum 31.03. des Folgejahres',
    ];

    protected $fillable = [
        'employee_id', 'title', 'valid_from', 'valid_to',
        'worktime_model', 'target_hours', 'workdays', 'vacation_days_per_year',
        'break_rules', 'balance_tolerance_minutes', 'extra_vacation_expiry',
    ];

    protected $casts = [
        'valid_from' => 'date',
        'valid_to' => 'date',
        'target_hours' => 'decimal:2',
        'workdays' => 'array',
        'vacation_days_per_year' => 'decimal:1',
        'break_rules' => 'array',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * ISO weekday numbers (Mon=1..Sun=7) that count as working days.
     *
     * Auf int normalisiert: aus der Checkbox-Liste kommen die Wochentage je
     * nach Weg als Strings zurück, und der strikte Vergleich unten würde dann
     * keinen einzigen Tag als Arbeitstag erkennen.
     */
    public function workdayList(): array
    {
        return ! empty($this->workdays)
            ? array_map('intval', $this->workdays)
            : [1, 2, 3, 4, 5];
    }

    public function isWorkday(Carbon $date): bool
    {
        return in_array((int) $date->isoWeekday(), $this->workdayList(), true);
    }

    /**
     * How much of a day is worked: 0.0 outside the contract's weekdays or on a
     * full public holiday, 0.5 on a half one, otherwise 1.0.
     *
     * Die eine Stelle, an der das entschieden wird — das Soll, der
     * Urlaubsverbrauch und die Abwesenheitsübersicht müssen sich einig sein.
     * Ohne Vertrag gilt die Mo–Fr-Annahme, wie überall sonst auch.
     */
    public static function workdayFactor(?self $contract, CarbonInterface $day): float
    {
        $workdays = $contract?->workdayList() ?? [1, 2, 3, 4, 5];

        if (! in_array((int) $day->isoWeekday(), $workdays, true)) {
            return 0.0;
        }

        return Holiday::workFactor($day);
    }

    /** Whether a day is worked at all — a half day still counts as worked. */
    public static function countsAsWorkday(?self $contract, CarbonInterface $day): bool
    {
        return static::workdayFactor($contract, $day) > 0.0;
    }

    /**
     * The break staircase that applies to this contract: its own override, or
     * the global default from the settings. Entries are normalized to
     * ['from_minutes' => int, 'minutes' => int] and sorted ascending.
     */
    public function breakRules(): array
    {
        return static::normalizeBreakRules($this->break_rules ?: null)
            ?? static::globalBreakRules();
    }

    /** The app-wide default staircase (settings, falling back to ArbZG). */
    public static function globalBreakRules(): array
    {
        return static::normalizeBreakRules(Setting::get('break_rules'))
            ?? self::DEFAULT_BREAK_RULES;
    }

    /** Null for an empty/unusable staircase, so callers can fall back. */
    public static function normalizeBreakRules(mixed $rules): ?array
    {
        if (! is_array($rules)) {
            return null;
        }

        $clean = [];
        foreach ($rules as $rule) {
            $from = (int) ($rule['from_minutes'] ?? 0);
            $minutes = (int) ($rule['minutes'] ?? 0);
            if ($from >= 0 && $minutes > 0) {
                $clean[] = ['from_minutes' => $from, 'minutes' => $minutes];
            }
        }
        usort($clean, fn (array $a, array $b) => $a['from_minutes'] <=> $b['from_minutes']);

        return $clean ?: null;
    }

    /** Tolerance in minutes for this contract: its own override, or the global one. */
    /** Vereinbarter Verfall des Mehrurlaubs; Unbekanntes gilt als kein Verfall. */
    public function extraVacationExpiry(): string
    {
        $rule = $this->extra_vacation_expiry ?? self::EXTRA_VACATION_NONE;

        return isset(self::EXTRA_VACATION_RULES[$rule]) ? $rule : self::EXTRA_VACATION_NONE;
    }

    public function balanceTolerance(): int
    {
        return $this->balance_tolerance_minutes !== null
            ? max(0, (int) $this->balance_tolerance_minutes)
            : static::globalBalanceTolerance();
    }

    /** The app-wide default tolerance (settings, falling back to 5 min; 0 = off). */
    public static function globalBalanceTolerance(): int
    {
        $value = Setting::get('balance_tolerance_minutes');

        return $value === null ? self::DEFAULT_BALANCE_TOLERANCE : max(0, (int) $value);
    }

    /**
     * Expected working minutes on a given date for this contract's model.
     * Non-workdays and tracking-only contracts yield 0.
     */
    public function expectedMinutesForDate(Carbon $date): int
    {
        if ($this->worktime_model === self::MODEL_TRACKING) {
            return 0;
        }
        // Non-workdays and public holidays carry no expected time (paid day off);
        // a half holiday halves it.
        $factor = static::workdayFactor($this, $date);
        if ($factor <= 0.0) {
            return 0;
        }

        $hours = (float) $this->target_hours;
        $workdaysPerWeek = max(count($this->workdayList()), 1);

        $full = match ($this->worktime_model) {
            self::MODEL_DAILY => $hours * 60,
            self::MODEL_WEEKLY => $hours * 60 / $workdaysPerWeek,
            self::MODEL_MONTHLY => $hours * 60 / max($this->workdaysInMonth($date), 1),
            default => 0.0,
        };

        return (int) round($full * $factor);
    }

    /**
     * Workdays in the month, excluding public holidays, so the monthly target is
     * distributed only over days actually worked. Ein halber Feiertag zählt als
     * halber Tag, sonst verteilte sich das Monatssoll auf zu viele Tage.
     */
    private function workdaysInMonth(Carbon $date): float
    {
        $count = 0.0;
        $cursor = $date->copy()->startOfMonth();
        $end = $date->copy()->endOfMonth();
        while ($cursor->lte($end)) {
            $count += static::workdayFactor($this, $cursor);
            $cursor->addDay();
        }

        return $count;
    }
}
