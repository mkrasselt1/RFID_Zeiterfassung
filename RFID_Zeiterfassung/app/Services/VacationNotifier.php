<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\Employee;
use App\Models\VacationNotice;
use Carbon\Carbon;

/**
 * Erstellt und aktualisiert die Belehrung über den Resturlaub.
 *
 * Der Betrieb muss die Beschäftigten auffordern, ihren Urlaub zu nehmen, und
 * sie über den drohenden Verfall belehren — sonst verfällt der gesetzliche
 * Urlaub nicht (Rechtsprechung zu § 7 Abs. 3 BUrlG). Diese Belehrung ist also
 * kein Höflichkeitshinweis, sondern die Voraussetzung dafür, dass eine
 * Verfallsregel überhaupt greifen kann.
 *
 * Erzeugt wird sie mit dem Stand zum Zeitpunkt der Belehrung; ein erneuter Lauf
 * frischt eine bestehende auf, solange sie noch nicht bestätigt wurde. Nach der
 * Bestätigung bleibt sie unverändert stehen — sie ist dann ein Beleg, und
 * Belege schreibt man nicht um.
 */
class VacationNotifier
{
    /**
     * Die Belehrung für ein Jahr anlegen oder auffrischen.
     *
     * Gibt null zurück, wenn es nichts zu belehren gibt: kein gepflegter
     * Anspruch, oder kein Resturlaub offen.
     */
    public function noticeFor(Employee $employee, int $year, ?Carbon $asOf = null): ?VacationNotice
    {
        $asOf ??= Carbon::now();

        $available = $employee->vacationAvailable($year, $asOf);
        if ($available === null || $available <= 0) {
            return null;
        }

        $carry = $employee->vacationCarryoverSplit($year, $asOf);
        $taken = $employee->vacationTaken($year, $asOf);

        // Der offene Rest teilt sich wie der Übertrag: genommene Tage gehen
        // zuerst vom Mehrurlaub ab, also bleibt der gesetzliche Teil länger
        // stehen. Mehr als vorhanden kann nicht offen sein.
        $entitlement = $employee->vacationEntitlement($year) ?? 0.0;
        $contract = $employee->contractForVacationYear($year);
        $statutoryShare = min($entitlement, VacationAccount::statutoryDays($contract));

        $extraOpen = max(($carry->extra + ($entitlement - $statutoryShare)) - $taken, 0.0);
        $statutoryOpen = max($available - $extraOpen, 0.0);

        $existing = $employee->vacationNoticeFor($year);
        if ($existing?->acknowledged()) {
            // Bestätigt ist bestätigt: der Beleg bleibt, wie er war.
            return $existing;
        }

        $values = [
            'remaining_days' => round($available, 1),
            'statutory_days' => round($statutoryOpen, 1),
            'extra_days' => round($extraOpen, 1),
            'deadline' => $this->deadlineFor($contract, $year),
            'notified_at' => $asOf,
        ];

        if ($existing) {
            $existing->fill($values)->save();

            return $existing;
        }

        return $employee->vacationNotices()->create($values + ['year' => $year]);
    }

    /**
     * Bis wann der Urlaub zu nehmen ist — soweit überhaupt eine Frist gilt.
     *
     * Die Frist betrifft nur den Mehrurlaub, denn nur für den ist sie
     * vereinbart. Ohne Vereinbarung gibt es keine Frist zu nennen, und eine zu
     * erfinden wäre eine falsche Belehrung.
     */
    public function deadlineFor(?Contract $contract, int $year): ?Carbon
    {
        return match ($contract?->extraVacationExpiry() ?? Contract::EXTRA_VACATION_NONE) {
            Contract::EXTRA_VACATION_YEAR_END => Carbon::create($year, 12, 31),
            Contract::EXTRA_VACATION_MARCH_31 => Carbon::create($year + 1, 3, 31),
            default => null,
        };
    }
}
