<?php

namespace App\Mcp\Tools;

use App\Models\Absence;
use App\Models\Employee;
use App\Services\VacationAccount;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Zeigt den Urlaubsstand eines Mitarbeiters für ein Jahr: Anspruch, Übertrag '.
    'aus Vorjahren getrennt nach gesetzlichem Mindesturlaub und Mehrurlaub, '.
    'genommene Tage und was offen ist. Nennt auch die vereinbarte Verfallsregel '.
    'und ob über den Resturlaub belehrt wurde.'
)]
class VacationBalance extends Tool
{
    use ResolvesEmployeeAccess;

    public function handle(Request $request): Response
    {
        [$employee, $denied] = $this->resolveEmployee($request->get('employee_id'));
        if ($denied !== null) {
            return $denied;
        }

        $year = (int) ($request->get('year') ?: now()->year);
        $entitlement = $employee->vacationEntitlement($year);

        if ($entitlement === null) {
            return Response::text(
                $employee->name.": für {$year} ist kein Urlaubsanspruch im Vertrag hinterlegt. "
                .'Genommen wurden '.Absence::formatDays($employee->vacationTaken($year)).' Tage.'
            );
        }

        $asOf = Carbon::now();
        $carry = $employee->vacationCarryoverSplit($year, $asOf);
        $taken = $employee->vacationTaken($year);
        $contract = $employee->contractForVacationYear($year);
        $statutory = min($entitlement, VacationAccount::statutoryDays($contract));

        $d = fn (float $v) => Absence::formatDays($v);

        $lines = [
            $employee->name." — Urlaub {$year}",
            '',
            'Anspruch:            '.$d($entitlement).' Tage'
                .' (davon gesetzlich '.$d($statutory).', Mehrurlaub '.$d($entitlement - $statutory).')',
            'Übertrag Vorjahre:   '.$d($carry->total()).' Tage'
                .' (gesetzlich '.$d($carry->statutory).', Mehrurlaub '.$d($carry->extra).')',
            'Genommen:            '.$d($taken).' Tage',
            'Offen:               '.$d($employee->vacationAvailable($year, $asOf)).' Tage',
            '',
            'Verfall Mehrurlaub:  '.match ($contract?->extraVacationExpiry()) {
                \App\Models\Contract::EXTRA_VACATION_YEAR_END => 'zum 31.12.',
                \App\Models\Contract::EXTRA_VACATION_MARCH_31 => 'zum 31.03. des Folgejahres',
                default => 'kein Verfall vereinbart',
            },
        ];

        $notice = $employee->vacationNoticeFor($year);
        $lines[] = 'Belehrung:           '.match (true) {
            $notice?->acknowledged() => 'bestätigt am '.$notice->acknowledged_at->format('d.m.Y'),
            $notice !== null => 'gezeigt am '.$notice->notified_at->format('d.m.Y').', noch nicht bestätigt',
            default => 'noch nicht erfolgt',
        };

        // Ohne Belehrung verfällt der gesetzliche Urlaub nicht — das gehört in
        // die Antwort, sonst zieht jemand aus der Verfallsregel den falschen
        // Schluss.
        if (! $notice?->acknowledged() && $carry->statutory > 0) {
            $lines[] = '';
            $lines[] = 'Hinweis: Ohne nachgewiesene Belehrung über den drohenden Verfall '
                .'verfällt der gesetzliche Mindesturlaub nicht (§ 7 Abs. 3 BUrlG und die '
                .'Rechtsprechung dazu). Die Verfallsregel oben betrifft nur den Mehrurlaub.';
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
            'year' => $schema->integer()
                ->description('Urlaubsjahr. Ohne Angabe das laufende Jahr.'),
        ];
    }
}
