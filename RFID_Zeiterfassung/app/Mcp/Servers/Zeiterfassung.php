<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AbsenceOverview;
use App\Mcp\Tools\EmployeeLookup;
use App\Mcp\Tools\OvertimeBalance;
use App\Mcp\Tools\VacationBalance;
use App\Mcp\Tools\WorkTimeOverview;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Zeiterfassung')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
Lesezugriff auf die Arbeitszeiterfassung eines Betriebs: Mitarbeiter,
Arbeitszeiten, Überstundensaldo, Urlaub und Abwesenheiten.

Beginne mit `employee_lookup`, um die Kennung einer Person zu erhalten — alle
anderen Werkzeuge brauchen sie.

Dieser Server liest nur. Stempelungen, Abwesenheiten und Saldo-Korrekturen
werden hier nicht geändert; das geschieht im Panel oder über die Admin-API,
wo jede Änderung protokolliert wird.

Zwei Dinge, die bei Antworten über Urlaub wichtig sind: Der gesetzliche
Mindesturlaub von vier Wochen verfällt nicht allein durch Zeitablauf, sondern
nur, wenn der Betrieb nachweislich zur Urlaubsnahme aufgefordert und über den
Verfall belehrt hat. Eine im Vertrag hinterlegte Verfallsregel betrifft
ausschließlich den Mehrurlaub darüber. `vacation_balance` weist beides getrennt
aus — gib das so weiter und ziehe keine eigenen Schlüsse über verfallene Tage.

Die Daten sind Personaldaten. Gib nur weiter, wonach gefragt wurde, und nenne
keine Namen Dritter, wenn nach einer einzelnen Person gefragt wurde.
TEXT)]
class Zeiterfassung extends Server
{
    protected array $tools = [
        EmployeeLookup::class,
        WorkTimeOverview::class,
        OvertimeBalance::class,
        VacationBalance::class,
        AbsenceOverview::class,
    ];

    protected array $resources = [
        //
    ];

    protected array $prompts = [
        //
    ];
}
