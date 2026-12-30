<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\Employee;
use Carbon\Carbon;

/**
 * Wie viel Urlaub in ein Jahr übergeht — getrennt nach gesetzlichem Anspruch
 * und Mehrurlaub.
 *
 * Die Trennung ist keine Förmelei, sondern der Kern der Sache. Der gesetzliche
 * Mindesturlaub (§ 3 BUrlG, vier Wochen) verfällt nach der Rechtsprechung zu
 * § 7 Abs. 3 BUrlG nur, wenn der Betrieb zur Urlaubsnahme aufgefordert und über
 * den drohenden Verfall belehrt hat — ein Verfall nach Kalender allein wäre
 * unwirksam. Für den Mehrurlaub darf dagegen vereinbart werden, dass er zum
 * Jahresende oder zum 31. März verfällt.
 *
 * Deshalb führt diese Rechnung zwei Töpfe und wendet die Verfallsregel des
 * Vertrags nur auf den zweiten an.
 *
 * **Verbrauchsreihenfolge:** genommener Urlaub geht zuerst vom Topf ab, der
 * zuerst verfällt — also erst der übertragene Mehrurlaub, dann der übertragene
 * gesetzliche, dann der Mehrurlaub des Jahres, zuletzt der gesetzliche des
 * Jahres. Das ist die für Beschäftigte günstigste Reihenfolge: sie lässt am
 * Ende das stehen, was am längsten hält.
 */
class VacationAccount
{
    /** Vier Wochen, § 3 Abs. 1 BUrlG — gerechnet in Arbeitstagen des Vertrags. */
    private const STATUTORY_WEEKS = 4;

    public function __construct(
        public readonly float $statutory,
        public readonly float $extra,
    ) {
    }

    public function total(): float
    {
        return $this->statutory + $this->extra;
    }

    /**
     * Was zu Beginn von `$year` aus den Vorjahren übrig ist.
     *
     * `$asOf` wird nur für die 31.-März-Regel gebraucht: davor steht der
     * übertragene Mehrurlaub noch zur Verfügung, danach nicht mehr. Ohne
     * Angabe gilt der Stand zum Jahresanfang, also vor jedem Verfall.
     */
    public static function carriedInto(Employee $employee, int $year, ?Carbon $asOf = null): self
    {
        $firstYear = $employee->vacationFirstYear();
        if ($firstYear === null || $firstYear >= $year) {
            return new self(0.0, 0.0);
        }

        $statutory = 0.0;
        $extra = 0.0;

        for ($y = $firstYear; $y < $year; $y++) {
            $entitlement = $employee->vacationEntitlement($y);
            if ($entitlement === null) {
                // Kein gepflegter Anspruch: das Jahr trägt nichts bei, statt
                // als Minusübertrag durchzuschlagen.
                continue;
            }

            $contract = $employee->contractForVacationYear($y);
            $statutoryShare = min($entitlement, static::statutoryDays($contract));

            [$statutory, $extra] = static::spend(
                $statutory,
                $extra + ($entitlement - $statutoryShare),
                $statutory + $statutoryShare,
                $employee->vacationTaken($y),
            );

            // Jahreswechsel: der Mehrurlaub verfällt je nach Vereinbarung, der
            // gesetzliche Teil geht ungekürzt weiter.
            $extra = static::surviveYearEnd($extra, $contract, $y, $year, $asOf);
        }

        return new self($statutory, $extra);
    }

    /**
     * Genommene Tage auf die Töpfe verteilen.
     *
     * @return array{0: float, 1: float} verbleibend als [gesetzlich, mehr]
     */
    private static function spend(float $carriedStatutory, float $extraPool, float $statutoryPool, float $taken): array
    {
        // Zuerst der Mehrurlaub, weil er als Erstes verfällt.
        $fromExtra = min($taken, max($extraPool, 0.0));
        $extraPool -= $fromExtra;
        $taken -= $fromExtra;

        // Was bleibt, geht vom gesetzlichen Topf ab. Ein Vorgriff über den
        // Anspruch hinaus bleibt dort als Minus stehen — der ist echt.
        $statutoryPool -= $taken;

        unset($carriedStatutory);

        return [$statutoryPool, $extraPool];
    }

    /**
     * Wie viel Mehrurlaub den Jahreswechsel übersteht.
     *
     * `year_end` lässt nichts übrig. `march_31` nimmt ihn ins Folgejahr mit und
     * lässt ihn dort am 31. März verfallen — gerechnet wird das über `$asOf`:
     * für ein später liegendes Jahr ist er ohnehin fort.
     */
    private static function surviveYearEnd(
        float $extra, ?Contract $contract, int $from, int $into, ?Carbon $asOf
    ): float {
        return match ($contract?->extraVacationExpiry() ?? Contract::EXTRA_VACATION_NONE) {
            Contract::EXTRA_VACATION_YEAR_END => 0.0,
            Contract::EXTRA_VACATION_MARCH_31 => static::survivesMarch($from, $into, $asOf) ? $extra : 0.0,
            default => $extra,
        };
    }

    /** Übersteht Mehrurlaub aus `$from` den Stichtag noch? */
    private static function survivesMarch(int $from, int $into, ?Carbon $asOf): bool
    {
        // Nur der Übertrag aus dem unmittelbaren Vorjahr kann überhaupt noch da
        // sein; alles Ältere hat den 31. März längst hinter sich.
        if ($from !== $into - 1) {
            return false;
        }

        // Ohne Stichtag gilt der Stand zum Jahresanfang — da lebt er noch.
        return $asOf === null || $asOf->lte(Carbon::create($into, 3, 31)->endOfDay());
    }

    /** Gesetzlicher Mindesturlaub in Arbeitstagen dieses Vertrags. */
    public static function statutoryDays(?Contract $contract): float
    {
        $workdaysPerWeek = $contract ? count($contract->workdayList()) : 5;

        return (float) (self::STATUTORY_WEEKS * max($workdaysPerWeek, 1));
    }
}
