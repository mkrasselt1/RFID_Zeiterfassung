<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nachweis der Mitwirkungsobliegenheit beim Urlaub.
 *
 * Nach der Rechtsprechung zu § 7 Abs. 3 BUrlG verfällt Urlaub nur, wenn der
 * Betrieb die Beschäftigten konkret aufgefordert hat, ihn zu nehmen, und sie
 * über den drohenden Verfall belehrt hat. Ohne diesen Nachweis bleibt der
 * Anspruch bestehen — und ein Arbeitszeitkonto, das ihn trotzdem gelöscht hat,
 * belegt im Streitfall gegen den Betrieb.
 *
 * Diese Tabelle ist dieser Nachweis: je Mitarbeiter und Urlaubsjahr, mit dem
 * Stand, der gezeigt wurde, der genannten Frist, dem Zeitpunkt der Belehrung
 * und dem der Kenntnisnahme durch die Person selbst.
 *
 * Der Stand wird mitgeschrieben, nicht nur verlinkt: eine Belehrung muss auch
 * Jahre später zeigen, worüber belehrt wurde, auch wenn sich der Anspruch
 * seither geändert hat.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vacation_notices')) {
            return;
        }

        Schema::create('vacation_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            // Der Stand im Moment der Belehrung, festgehalten statt berechnet.
            $table->decimal('remaining_days', 5, 1);
            $table->decimal('statutory_days', 5, 1);
            $table->decimal('extra_days', 5, 1);
            // Bis wann der Urlaub zu nehmen ist, soweit eine Frist gilt.
            $table->date('deadline')->nullable();
            $table->dateTime('notified_at');
            // Gesetzt, sobald die Person selbst bestätigt hat.
            $table->dateTime('acknowledged_at')->nullable();
            $table->timestamps();

            // Eine Belehrung je Person und Jahr; ein erneuter Lauf frischt sie
            // auf, statt eine zweite danebenzulegen.
            $table->unique(['employee_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vacation_notices');
    }
};
