<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Setting;
use App\Models\UserLog;
use App\Models\WorkDay;
use Carbon\Carbon;

/**
 * Builds the per-employee monthly worktime report (Arbeitszeitnachweis).
 * Displays whole weeks as 7-day blocks (Mon–Sun) — including days from the
 * adjacent months so every week is complete — with weekly subtotals and a
 * month summary. Spillover days are flagged (`in_month=false`) and excluded
 * from the month totals. Shared by the panel page and the PDF export.
 */
class WorktimeReport
{
    private static array $weekdays = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];

    public function __construct(private WorktimeService $worktime)
    {
    }

    public function forMonth(Employee $employee, int $year, int $month): array
    {
        $monthStart = Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $displayStart = $monthStart->copy()->startOfWeek(Carbon::MONDAY);
        $displayEnd = $monthEnd->copy()->endOfWeek(Carbon::SUNDAY);

        // Ensure the ledger is current for everything we display.
        $this->worktime->recalculateRange($employee, $displayStart, $displayEnd);

        $tz = Setting::get('timezone', 'Europe/Berlin');

        $ledger = WorkDay::where('employee_id', $employee->id)
            ->whereBetween('work_date', [$displayStart->toDateString(), $displayEnd->toDateString()])
            ->with('absence')
            ->get()->keyBy(fn (WorkDay $w) => substr((string) $w->work_date, 0, 10));

        // Displayed in/out times follow the same stamped attribution as the ledger.
        $logsByDate = UserLog::where('employee_id', $employee->id)
            ->whereBetween('checkindate', [$displayStart->toDateString(), $displayEnd->toDateString()])
            ->get()->groupBy(fn (UserLog $l) => substr((string) $l->checkindate, 0, 10));

        $weeks = [];
        $monthSum = ['ist' => 0, 'soll' => 0, 'saldo' => 0, 'pause' => 0];
        $absenceDays = [];
        // Ein Urlaub von Samstag bis Freitag kostet fünf Tage, nicht sieben:
        // gezählt wird, was laut Vertrag überhaupt gearbeitet worden wäre.
        $absenceContract = $employee->activeContractOn($monthStart);

        for ($cursor = $displayStart->copy(); $cursor->lte($displayEnd); $cursor->addDay()) {
            $key = $cursor->toDateString();
            $inMonth = $cursor->between($monthStart, $monthEnd);
            $wd = $ledger->get($key);
            $logs = $logsByDate->get($key);

            $ist = (int) ($wd->worked_minutes ?? 0);
            $soll = (int) ($wd->expected_minutes ?? 0);
            $saldo = (int) ($wd->balance_minutes ?? 0);
            $pause = (int) ($wd->break_minutes ?? 0);
            // Rohwert vor der Toleranz — zählt nirgends mit, macht aber sichtbar,
            // warum ein Tag als 0 in die Summe eingeht.
            $saldoRoh = (int) ($wd->raw_balance_minutes ?? 0);

            $hint = '';
            if ($wd?->absence) {
                $hint = Absence::TYPES[$wd->absence->type] ?? $wd->absence->type;
            } elseif (Holiday::isHoliday($cursor)) {
                $hint = Holiday::map()[$cursor->format('Y-m-d')] ?? 'Feiertag';
            } elseif ($cursor->isWeekend()) {
                $hint = 'Wochenende';
            }

            $row = [
                'date' => $key,
                'day' => $cursor->format('d.'),
                'wd' => self::$weekdays[$cursor->isoWeekday()],
                'in' => $logs ? $this->localTime($key, $logs->min('timein'), $tz) : '',
                'out' => $logs ? $this->localTime($key, $logs->where('card_out', 1)->max('timeout'), $tz) : '',
                'multiple' => $logs && $logs->count() > 1,
                'pause' => $pause,
                'ist' => $ist,
                'soll' => $soll,
                'saldo' => $saldo,
                'saldo_roh' => $saldoRoh,
                'toleriert' => $saldo === 0 && $saldoRoh !== 0,
                'hint' => $hint,
                'in_month' => $inMonth,
                'weekend' => $cursor->isWeekend(),
            ];

            $weekKey = $cursor->isoFormat('GGGG-WW');
            $weeks[$weekKey]['kw'] ??= (int) $cursor->isoWeek();
            $weeks[$weekKey]['rows'][] = $row;
            $weeks[$weekKey]['sum']['ist'] = ($weeks[$weekKey]['sum']['ist'] ?? 0) + $ist;
            $weeks[$weekKey]['sum']['soll'] = ($weeks[$weekKey]['sum']['soll'] ?? 0) + $soll;
            $weeks[$weekKey]['sum']['saldo'] = ($weeks[$weekKey]['sum']['saldo'] ?? 0) + $saldo;
            $weeks[$weekKey]['sum']['pause'] = ($weeks[$weekKey]['sum']['pause'] ?? 0) + $pause;

            if ($inMonth) {
                $monthSum['ist'] += $ist;
                $monthSum['soll'] += $soll;
                $monthSum['saldo'] += $saldo;
                $monthSum['pause'] += $pause;
                $absenceFactor = Contract::workdayFactor($absenceContract, $cursor);
                if ($wd?->absence && $absenceFactor > 0.0) {
                    $type = $wd->absence->type;
                    $absenceDays[$type] = ($absenceDays[$type] ?? 0.0)
                        + ($wd->absence->half_day ? $absenceFactor * 0.5 : $absenceFactor);
                }
            }
        }

        // Year view: carryover from previous years + this year's running balance.
        $goLive = Setting::get('tracking_start');
        $base = fn () => WorkDay::where('employee_id', $employee->id)
            ->when($goLive, fn ($q) => $q->where('work_date', '>=', $goLive));
        // Ein Nachweis für den April ist der Stand zum 30. April — nicht der von
        // heute. Alles, was übers Jahr summiert, endet daher am Monatsende, im
        // laufenden Monat heute. Sonst stünde im April-Nachweis der Sommerurlaub
        // und ein Saldo, den es damals noch nicht gab.
        // Nur der laufende Monat endet bei heute. Ein künftiger Monat endet an
        // seinem Monatsende — sonst läge der Stichtag vor dem Monat und der
        // Nachweis widerspräche sich, etwa "Urlaub: 7" neben "Resturlaub 30 von 30".
        $asOf = Carbon::now()->between($monthStart, $monthEnd)
            ? Carbon::now()->startOfDay()
            : $monthEnd->copy();

        $yearStart = Carbon::create($year, 1, 1)->startOfDay();

        // Manuelle Korrekturen zählen wie Ledger-Tage, nur zu ihrem Buchungstag:
        // eine Bereinigung zum 1. Januar landet im neuen Jahr, nicht im Übertrag.
        $carryover = (int) $base()->where('work_date', '<', "{$year}-01-01")->sum('balance_minutes')
            + $employee->balanceAdjustmentMinutes(null, $yearStart->copy()->subDay());
        $yearBalance = (int) $base()
            ->whereBetween('work_date', ["{$year}-01-01", $asOf->toDateString()])->sum('balance_minutes')
            + $employee->balanceAdjustmentMinutes($yearStart, $asOf);

        return [
            'employee' => $employee,
            'contract' => $employee->activeContractOn($monthStart),
            'period' => $monthStart,
            'weeks' => array_values($weeks),
            'month_sum' => $monthSum,
            'carryover' => $carryover,
            'year_balance' => $yearBalance,
            'total_balance' => $carryover + $yearBalance,
            'as_of' => $asOf,
            'vacation_entitlement' => $employee->vacationEntitlement($year),
            // Was aus den Vorjahren offen übergeht. Noch ohne Verfall — der
            // hängt nicht am Kalender, sondern an der Mitwirkung des Betriebs.
            'vacation_carryover' => $employee->vacationCarryover($year),
            'vacation_taken' => $employee->vacationTaken($year, $asOf),
            'vacation_left' => $employee->vacationBalance($year, $asOf),
            'special_taken' => $employee->specialLeaveTaken($year, $asOf),
            'absence_days' => $absenceDays,
        ];
    }

    /** Stored times are already in local time — show them as-is (HH:MM). */
    private function localTime(?string $date, ?string $time, string $tz): string
    {
        if (! $time || $time === '00:00:00') {
            return '';
        }

        return substr((string) $time, 0, 5);
    }

    /** Ist/Soll/Pause are always h:mm; balances go through BalanceFormat. */
    public static function hhmm(int $minutes): string
    {
        return BalanceFormat::hhmm($minutes);
    }

    /** Render a signed balance in the operator's configured format. */
    public static function saldo(int $minutes): string
    {
        return BalanceFormat::make($minutes);
    }
}
