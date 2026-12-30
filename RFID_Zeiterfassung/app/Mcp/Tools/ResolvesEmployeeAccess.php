<?php

namespace App\Mcp\Tools;

use App\Models\Employee;
use Laravel\Mcp\Response;

/**
 * Wer über MCP wessen Daten sehen darf.
 *
 * Seit die Anmeldung über OAuth läuft, weiß der Server, welche Person fragt —
 * und kann sich an dieselben Regeln halten wie das Panel: Beschäftigte sehen
 * ihre eigenen Zeiten, Personal und Administration die aller.
 *
 * Vorher hing alles an einem gemeinsamen Token: wer es hatte, las die
 * Arbeitszeiten und Abwesenheitsgründe des ganzen Betriebs. Das war für eine
 * Auskunft an die Buchhaltung bequem und für alles andere zu viel.
 */
trait ResolvesEmployeeAccess
{
    /** Die angemeldete Person. */
    protected function actor(): ?Employee
    {
        $user = auth()->user();

        return $user instanceof Employee ? $user : null;
    }

    protected function actorManagesPeople(): bool
    {
        return $this->actor()?->canManagePeople() ?? false;
    }

    /**
     * Den angefragten Mitarbeiter auflösen — oder sagen, warum nicht.
     *
     * Ohne Angabe gilt die angemeldete Person selbst; das ist der häufige Fall
     * ("wie viele Überstunden habe ich?") und spart den Umweg über
     * employee_lookup.
     *
     * @return array{0: ?Employee, 1: ?Response} Mitarbeiter oder Fehlerantwort
     */
    protected function resolveEmployee(mixed $employeeId): array
    {
        $actor = $this->actor();
        if ($actor === null) {
            return [null, Response::error('Nicht angemeldet.')];
        }

        if ($employeeId === null) {
            return [$actor, null];
        }

        $employeeId = (int) $employeeId;

        if (! $this->actorManagesPeople() && $employeeId !== (int) $actor->id) {
            // Bewusst dieselbe Antwort wie für "gibt es nicht": sonst ließe
            // sich über die Schnittstelle herausfinden, welche Kennungen
            // vergeben sind.
            return [null, Response::error('Mitarbeiter nicht gefunden oder kein Zugriff.')];
        }

        $employee = Employee::find($employeeId);
        if ($employee === null) {
            return [null, Response::error('Mitarbeiter nicht gefunden oder kein Zugriff.')];
        }

        return [$employee, null];
    }
}
