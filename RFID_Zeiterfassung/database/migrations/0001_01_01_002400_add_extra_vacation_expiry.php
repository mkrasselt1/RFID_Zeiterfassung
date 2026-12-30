<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Verfallsregel für den übergesetzlichen Urlaub, je Vertrag.
 *
 * Der gesetzliche Mindesturlaub (§ 3 BUrlG: vier Wochen) und alles darüber sind
 * rechtlich nicht dasselbe. Beim Mindesturlaub darf vertraglich nicht zu Lasten
 * der Beschäftigten abgewichen werden, und nach der Rechtsprechung zu § 7 Abs. 3
 * BUrlG verfällt er nur, wenn der Betrieb zur Urlaubsnahme aufgefordert und über
 * den Verfall belehrt hat. Beim Mehrurlaub lässt sich dagegen vereinbaren, dass
 * er zum Jahresende oder zum 31. März verfällt.
 *
 * Darum steht hier nur die Regel für den Mehrurlaub. Der gesetzliche Teil
 * errechnet sich aus den Arbeitstagen des Vertrags und ist nicht einstellbar.
 *
 * Voreingestellt ist "kein Verfall": wer nichts vereinbart hat, soll nicht
 * dadurch Ansprüche verlieren, dass diese Software ein Feld bekommen hat.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('contracts', 'extra_vacation_expiry')) {
            Schema::table('contracts', function (Blueprint $table) {
                $table->string('extra_vacation_expiry', 20)->default('none');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('contracts', 'extra_vacation_expiry')) {
            Schema::table('contracts', fn (Blueprint $table) => $table->dropColumn('extra_vacation_expiry'));
        }
    }
};
