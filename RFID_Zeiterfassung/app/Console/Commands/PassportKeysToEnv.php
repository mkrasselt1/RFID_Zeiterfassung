<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Passport\Passport;

/**
 * Gibt die OAuth-Schlüssel als `.env`-Zeilen aus.
 *
 * Passport nimmt die Schlüssel aus der Umgebung, wenn `PASSPORT_PRIVATE_KEY`
 * und `PASSPORT_PUBLIC_KEY` gesetzt sind, und greift nur sonst zur Datei
 * (`PassportServiceProvider::makeCryptKey()`). Das hilft überall dort, wo
 * `storage/` nicht beschreibbar ist, bei jedem Deployment neu angelegt wird
 * oder der Pfad nicht stimmt — die drei häufigsten Gründe, warum der Login mit
 * „Invalid key supplied" scheitert.
 *
 * Die Zeilenumbrüche werden als `\n` geschrieben: Passport setzt sie beim Lesen
 * zurück, und eine `.env` verträgt keine echten Umbrüche im Wert.
 */
class PassportKeysToEnv extends Command
{
    protected $signature = 'passport:keys-env {--generate : Fehlende Schlüssel vorher erzeugen}';

    protected $description = 'Gibt die OAuth-Schlüssel als .env-Zeilen aus (statt als Datei).';

    public function handle(): int
    {
        if ($this->option('generate')) {
            $this->call('passport:keys', ['--force' => true]);
        }

        $lines = [];

        foreach (['private', 'public'] as $type) {
            $path = Passport::keyPath("oauth-{$type}.key");

            if (! is_file($path) || ! is_readable($path)) {
                $this->error("Nicht lesbar: {$path}");
                $this->line('Erst `php artisan passport:keys` ausführen, oder hier --generate anhängen.');

                return self::FAILURE;
            }

            $contents = trim((string) file_get_contents($path));
            $lines[] = 'PASSPORT_'.strtoupper($type).'_KEY="'.str_replace("\n", '\n', $contents).'"';
        }

        $this->newLine();
        $this->line('Diese zwei Zeilen in die .env übernehmen:');
        $this->newLine();
        foreach ($lines as $line) {
            $this->line($line);
        }
        $this->newLine();
        $this->warn('Danach `php artisan config:clear` — und bei gecachter Konfiguration '
            .'`php artisan config:cache` erneut, sonst gilt der alte Stand weiter.');
        $this->line('Die Schlüsseldateien werden dann nicht mehr gebraucht; '
            .'der private Schlüssel gehört wie das Datenbankpasswort behandelt.');

        return self::SUCCESS;
    }
}
