<?php

namespace App\Mcp\Tools;

use App\Models\Employee;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Findet Mitarbeiter nach Name, E-Mail oder Personalnummer und gibt deren '.
    'Kennung zurück. Die Kennung brauchen alle anderen Werkzeuge. Ohne Suchbegriff '.
    'werden die aktiven Mitarbeiter aufgelistet.'
)]
class EmployeeLookup extends Tool
{
    use ResolvesEmployeeAccess;

    public function handle(Request $request): Response
    {
        $actor = $this->actor();
        if ($actor === null) {
            return Response::error('Nicht angemeldet.');
        }

        // Wer keine Personalverantwortung hat, sieht hier nur sich selbst. Eine
        // Mitarbeiterliste ist für sich genommen schon eine Auskunft über
        // andere Leute.
        if (! $this->actorManagesPeople()) {
            return Response::text(sprintf(
                "Ihre Kennung: #%d  %s  <%s>\n\n".
                'Die Liste aller Mitarbeiter ist Personal und Administration vorbehalten.',
                $actor->id, $actor->name, $actor->email,
            ));
        }

        $query = trim((string) $request->get('query', ''));

        $employees = Employee::query()
            ->when($query !== '', fn ($q) => $q->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                    ->orWhere('email', 'like', "%{$query}%")
                    ->orWhere('personnel_number', 'like', "%{$query}%");
            }))
            ->when(! $request->get('include_inactive', false), fn ($q) => $q->where('is_active', true))
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'email', 'personnel_number', 'role', 'is_active']);

        if ($employees->isEmpty()) {
            return Response::text($query === ''
                ? 'Keine aktiven Mitarbeiter vorhanden.'
                : "Keine Mitarbeiter gefunden für: {$query}");
        }

        $lines = $employees->map(fn (Employee $e) => sprintf(
            '#%d  %s  <%s>%s%s',
            $e->id,
            $e->name,
            $e->email,
            $e->personnel_number ? '  Pers.-Nr. '.$e->personnel_number : '',
            $e->is_active ? '' : '  [inaktiv]',
        ))->implode("\n");

        return Response::text($employees->count()." Treffer:\n".$lines);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->description('Name, E-Mail oder Personalnummer, auch teilweise. '
                    .'Leer lassen, um alle aktiven Mitarbeiter zu sehen.'),
            'include_inactive' => $schema->boolean()
                ->description('Ausgeschiedene Mitarbeiter mit auflisten. Standard: nein.'),
        ];
    }
}
