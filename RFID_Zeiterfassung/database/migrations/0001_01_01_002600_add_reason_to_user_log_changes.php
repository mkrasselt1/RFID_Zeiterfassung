<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ein Grund zum Änderungsprotokoll.
 *
 * Bisher hielt das Protokoll fest, *wer* *was* *wann* geändert hat — aber nie,
 * *warum*. Solange Änderungen von Hand im Panel entstanden, war das zu
 * verschmerzen: wer dort tippt, weiß es. Mit dem Abgleich gegen den Google
 * Kalender ändert sich das. Dort wird eine Stempelung übernommen, weil ein
 * Termin es so sagt, und genau das muss am Eintrag selbst stehen. Sonst sieht
 * eine aus dem Kalender übernommene Zeit im Nachweis aus wie eine beliebige
 * Korrektur von Hand — und die Zeiterfassung ist der Beleg, an dem im Zweifel
 * jemand misst.
 *
 * `channel` wächst dafür von 10 auf 20 Zeichen: „calendar" passt zwar noch, aber
 * der nächste Kanal soll nicht wieder eine Wanderung durch die Tabelle kosten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('user_log_changes', 'reason')) {
            Schema::table('user_log_changes', function (Blueprint $table) {
                $table->string('reason', 255)->nullable()->after('channel');
            });
        }

        // SQLite kann Spalten nicht ändern; dort ist `string` ohnehin
        // längenlos, der Schritt also unnötig.
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('user_log_changes', function (Blueprint $table) {
                $table->string('channel', 20)->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('user_log_changes', 'reason')) {
            Schema::table('user_log_changes', fn (Blueprint $table) => $table->dropColumn('reason'));
        }
    }
};
