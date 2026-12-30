<?php

namespace App\Mcp\Tools;

use App\Models\Employee;
use App\Services\BalanceFormat;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Zeigt den Überstundensaldo eines Mitarbeiters: den Stand aus dem '.
    'Arbeitszeitkonto, gebuchte Saldo-Korrekturen und den Gesamtsaldo. '.
    'Die Kennung liefert employee_lookup.'
)]
class OvertimeBalance extends Tool
{
    use ResolvesEmployeeAccess;

    public function handle(Request $request): Response
    {
        [$employee, $denied] = $this->resolveEmployee($request->get('employee_id'));
        if ($denied !== null) {
            return $denied;
        }

        $asOf = $request->get('as_of') ? Carbon::parse($request->get('as_of')) : null;

        $total = $employee->overtimeBalanceMinutes($asOf);
        $adjustments = $employee->balanceAdjustmentMinutes(null, $asOf);
        $ledger = $total - $adjustments;

        $lines = [
            $employee->name.' — Überstunden'.($asOf ? ' zum '.$asOf->format('d.m.Y') : ''),
            '',
            'Aus dem Arbeitszeitkonto: '.BalanceFormat::make($ledger),
            'Saldo-Korrekturen:        '.BalanceFormat::make($adjustments),
            'Gesamtsaldo:              '.BalanceFormat::make($total),
        ];

        if ($adjustments !== 0) {
            $lines[] = '';
            $lines[] = 'Korrekturen im Einzelnen:';
            foreach ($employee->balanceAdjustments()->orderBy('effective_date')->get() as $a) {
                $lines[] = sprintf(
                    '  %s  %-12s  %s',
                    $a->effective_date->format('d.m.Y'),
                    BalanceFormat::make($a->minutes),
                    $a->note ?: '(ohne Grund)',
                );
            }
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
            'as_of' => $schema->string()
                ->description('Stichtag im Format JJJJ-MM-TT. Ohne Angabe gilt der heutige Stand.'),
        ];
    }
}
