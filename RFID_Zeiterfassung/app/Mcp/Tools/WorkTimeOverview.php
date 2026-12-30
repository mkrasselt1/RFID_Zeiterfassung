<?php

namespace App\Mcp\Tools;

use App\Models\Employee;
use App\Models\UserLog;
use App\Models\WorkDay;
use App\Services\BalanceFormat;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Zeigt die erfassten Zeiten eines Mitarbeiters für einen Zeitraum: je Tag die '.
    'Stempelungen, Ist, Soll und Saldo, dazu woher die Stempelung kam (Karte oder '.
    'Namensliste). Höchstens 62 Tage je Abfrage.'
)]
class WorkTimeOverview extends Tool
{
    use ResolvesEmployeeAccess;

    private const MAX_DAYS = 62;

    public function handle(Request $request): Response
    {
        [$employee, $denied] = $this->resolveEmployee($request->get('employee_id'));
        if ($denied !== null) {
            return $denied;
        }

        $from = Carbon::parse($request->get('from'))->startOfDay();
        $to = Carbon::parse($request->get('to'))->startOfDay();

        if ($to->lt($from)) {
            return Response::error('Das Ende liegt vor dem Anfang.');
        }
        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            return Response::error('Höchstens '.self::MAX_DAYS.' Tage je Abfrage. '
                .'Bitte den Zeitraum verkleinern.');
        }

        $days = WorkDay::where('employee_id', $employee->id)
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('work_date')
            ->get()
            ->keyBy(fn (WorkDay $w) => substr((string) $w->work_date, 0, 10));

        $logs = UserLog::where('employee_id', $employee->id)
            ->whereBetween('checkindate', [$from->toDateString(), $to->toDateString()])
            ->orderBy('timein')
            ->get()
            ->groupBy(fn (UserLog $l) => substr((string) $l->checkindate, 0, 10));

        $lines = [
            $employee->name.' — Zeiten '.$from->format('d.m.Y').' bis '.$to->format('d.m.Y'),
            '',
            'Datum        Rein   Raus   Ist      Soll     Saldo     Quelle',
        ];

        $sumWorked = 0;
        $sumExpected = 0;
        $sumBalance = 0;

        foreach ($days as $key => $day) {
            $dayLogs = $logs->get($key, collect());
            $sumWorked += (int) $day->worked_minutes;
            $sumExpected += (int) $day->expected_minutes;
            $sumBalance += (int) $day->balance_minutes;

            $lines[] = sprintf(
                '%s  %-5s  %-5s  %-7s  %-7s  %-8s  %s',
                Carbon::parse($key)->format('d.m. D'),
                substr((string) $dayLogs->first()?->timein, 0, 5) ?: '–',
                substr((string) $dayLogs->where('card_out', 1)->last()?->timeout, 0, 5) ?: '–',
                BalanceFormat::hhmm((int) $day->worked_minutes),
                BalanceFormat::hhmm((int) $day->expected_minutes),
                BalanceFormat::make((int) $day->balance_minutes),
                $dayLogs->contains(fn (UserLog $l) => $l->source === UserLog::SOURCE_KIOSK)
                    ? 'Namensliste' : ($dayLogs->isEmpty() ? '' : 'Karte'),
            );
        }

        if ($days->isEmpty()) {
            $lines[] = '(keine erfassten Tage in diesem Zeitraum)';
        } else {
            $lines[] = '';
            $lines[] = sprintf(
                'Summe:                 %-7s  %-7s  %s',
                BalanceFormat::hhmm($sumWorked),
                BalanceFormat::hhmm($sumExpected),
                BalanceFormat::make($sumBalance),
            );
        }

        return Response::text(implode("\n", $lines));
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'employee_id' => $schema->integer()
                ->description('Kennung des Mitarbeiters, siehe employee_lookup. Ohne Angabe '
                    .'die angemeldete Person selbst. Fremde Mitarbeiter dürfen nur Personal '
                    .'und Administration abfragen.'),
            'from' => $schema->string()
                ->description('Erster Tag, Format JJJJ-MM-TT.')
                ->required(),
            'to' => $schema->string()
                ->description('Letzter Tag, Format JJJJ-MM-TT.')
                ->required(),
        ];
    }
}
