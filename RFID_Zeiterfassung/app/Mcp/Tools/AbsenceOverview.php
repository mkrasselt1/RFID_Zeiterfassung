<?php

namespace App\Mcp\Tools;

use App\Models\Absence;
use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Listet Abwesenheiten — Urlaub, Krank, Sonderurlaub, Unbezahlt, '.
    'Überstundenabbau. Für die angemeldete Person, und für Personal und '.
    'Administration wahlweise für eine bestimmte oder für alle. Nach Status '.
    'gefiltert nützlich für die Frage, was noch zu genehmigen ist.'
)]
class AbsenceOverview extends Tool
{
    use ResolvesEmployeeAccess;

    public function handle(Request $request): Response
    {
        $actor = $this->actor();
        if ($actor === null) {
            return Response::error('Nicht angemeldet.');
        }

        $employeeId = $request->get('employee_id');

        if ($this->actorManagesPeople()) {
            // Personal und Administration dürfen auch über alle fragen; eine
            // angegebene Kennung muss es dann aber geben.
            if ($employeeId !== null && Employee::find($employeeId) === null) {
                return Response::error('Mitarbeiter nicht gefunden. Kennung über employee_lookup ermitteln.');
            }
        } else {
            // Alle anderen sehen ausschließlich ihre eigenen Abwesenheiten —
            // auch dann, wenn sie keine oder eine fremde Kennung mitschicken.
            if ($employeeId !== null && (int) $employeeId !== (int) $actor->id) {
                return Response::error('Mitarbeiter nicht gefunden oder kein Zugriff.');
            }
            $employeeId = $actor->id;
        }

        $status = $request->get('status');
        if ($status !== null && ! isset(Absence::STATUSES[$status])) {
            return Response::error('Unbekannter Status. Möglich: '
                .implode(', ', array_keys(Absence::STATUSES)));
        }

        $from = $request->get('from') ? Carbon::parse($request->get('from')) : Carbon::now()->startOfYear();
        $to = $request->get('to') ? Carbon::parse($request->get('to')) : Carbon::now()->endOfYear();

        $absences = Absence::query()
            ->with('employee')
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->whereDate('start_date', '<=', $to->toDateString())
            ->whereDate('end_date', '>=', $from->toDateString())
            ->orderBy('start_date')
            ->limit(200)
            ->get();

        if ($absences->isEmpty()) {
            return Response::text('Keine Abwesenheiten im Zeitraum '
                .$from->format('d.m.Y').' bis '.$to->format('d.m.Y').'.');
        }

        $lines = ['Abwesenheiten '.$from->format('d.m.Y').' bis '.$to->format('d.m.Y').':', ''];

        foreach ($absences as $a) {
            $lines[] = sprintf(
                '%s – %s  %-18s  %-6s  %-10s  %s',
                $a->start_date->format('d.m.Y'),
                $a->end_date->format('d.m.Y'),
                Absence::TYPES[$a->type] ?? $a->type,
                Absence::formatDays($a->dayCount()).' T',
                Absence::STATUSES[$a->status] ?? $a->status,
                $employeeId ? ($a->reason ?: '') : $a->employee?->name,
            );
        }

        $pending = $absences->where('status', Absence::STATUS_PENDING)->count();
        if ($pending > 0) {
            $lines[] = '';
            $lines[] = "Davon {$pending} noch zu genehmigen.";
        }

        return Response::text(implode("\n", $lines));
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'employee_id' => $schema->integer()
                ->description('Kennung des Mitarbeiters. Ohne Angabe alle Mitarbeiter — das '
                    .'dürfen allerdings nur Personal und Administration; alle anderen sehen '
                    .'immer nur ihre eigenen.'),
            'status' => $schema->string()
                ->description('Filter: pending, approved, rejected oder cancelled.'),
            'from' => $schema->string()
                ->description('Erster Tag, Format JJJJ-MM-TT. Ohne Angabe der Jahresanfang.'),
            'to' => $schema->string()
                ->description('Letzter Tag, Format JJJJ-MM-TT. Ohne Angabe das Jahresende.'),
        ];
    }
}
