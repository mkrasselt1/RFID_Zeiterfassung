# Deployment (Managed-Panel, z. B. Plesk/cPanel)

Die App ist Laravel 12 + Filament v3 — ein reiner FTP-Datei-Upload wie bei der
alten Plain-PHP-App genügt **nicht**. Voraussetzungen: PHP **8.2+**, Composer und
Cron im Panel, Document-Root frei wählbar.

> Nur **`RFID_Zeiterfassung/`** wird deployt (nicht `rfidattendance/` oder `src/`).

## Einmalige Einrichtung

1. **APP_KEY erzeugen** (lokal, einmal): `php artisan key:generate --show`
   → in die Server-`.env` eintragen und stabil halten.
2. **Code hochladen** (Panel-Git oder FTP) inkl. `vendor/` *oder* per Composer-Runner
   (siehe 4) installieren.
3. **Document-Root** der Domain `arbeitszeit.kaffeeteam.de` auf
   `…/RFID_Zeiterfassung/public` setzen.
4. **Composer** im Panel im Ordner `RFID_Zeiterfassung` ausführen:
   `composer install --no-dev --optimize-autoloader`
5. **.env** auf dem Server anlegen — Vorlage: `.env.production.example` → `.env`,
   DB-Zugangsdaten der **bestehenden** Produktions-MySQL eintragen.
6. **Migration** ausführen (Panel-Terminal oder einmaliger Task):
   `php artisan migrate --force`
   - Idempotent & datensicher: bestehende Tabellen/Daten bleiben, es kommen nur
     die neuen Tabellen (employees, contracts, work_days, absences, holidays,
     settings, sessions, cache, jobs) + `users.employee_id` + `admin.remember_token` dazu.
   - Bestehende `admin`-Konten werden als `employees` (Rolle admin) übernommen —
     **Login mit den vorhandenen Zugangsdaten** (Passwörter bleiben gültig).
   - **Kein** `db:seed` in Produktion (das wäre Demo-Daten)!
7. **Feiertage importieren:** `php artisan holidays:sync` (und fürs Folgejahr:
   `php artisan holidays:sync --year=$(date +%Y -d "+1 year")`).
   Bundesland danach unter *Einstellungen* prüfen (Default DE-SN).
8. **Schreibrechte:** `storage/` und `bootstrap/cache/` für den Webserver beschreibbar.
9. **Cron** im Panel anlegen (treibt nächtlichen Ledger-Neuaufbau + jährlichen
   Feiertagsimport):
   `* * * * * php /pfad/zu/RFID_Zeiterfassung/artisan schedule:run >> /dev/null 2>&1`
10. **Google-Kalender** (optional): unter *Einstellungen* Client-ID/Secret setzen,
    Redirect-URL `https://arbeitszeit.kaffeeteam.de/google/callback` in der Google
    Cloud Console hinterlegen, dann „Mit Google verbinden".

## Plesk konkret

**Hosting-Einstellungen → Document Root:**
`…/arbeitszeit.kaffeeteam.de/RFID_Zeiterfassung/public` — auf den `public`-Ordner,
**nicht** auf das Repo-Root (sonst lägen `.env`, `composer.json` und `storage/`
im Web). Beim aktuellen Setup liegt der Git-Checkout direkt unter der Domain,
nicht unter `httpdocs/`.

**PHP-Version:** ≥ 8.2 für die Domain auswählen (produktiv läuft 8.4).

**Git → „Zusätzliche Bereitstellungsaktionen"** — bewährte Fassung:

```sh
cd /var/www/vhosts/kaffeeteam.de/arbeitszeit.kaffeeteam.de/RFID_Zeiterfassung && /opt/plesk/php/8.4/bin/php /usr/lib/plesk-9.0/composer.phar install --no-dev --optimize-autoloader --no-interaction
/opt/plesk/php/8.4/bin/php /var/www/vhosts/kaffeeteam.de/arbeitszeit.kaffeeteam.de/RFID_Zeiterfassung/artisan migrate --force
/opt/plesk/php/8.4/bin/php /var/www/vhosts/kaffeeteam.de/arbeitszeit.kaffeeteam.de/RFID_Zeiterfassung/artisan optimize:clear
```

> **Jede Zeile muss für sich allein lauffähig sein.** Plesk führt die Zeilen in je
> eigener Shell aus — Variablen, `cd` und `set -e` wirken *nicht* über das
> Zeilenende hinaus. Ein Skript der Form `APP=…` / `cd $APP` / `composer install`
> läuft deshalb ins Leere: die Variable ist in Zeile 2 schon wieder leer und
> Composer sucht die `composer.json` im Domain-Root. Darum: absolute Pfade
> überall, und wo ein Arbeitsverzeichnis nötig ist (nur Composer), `cd … && …` in
> **derselben** Zeile. `artisan` braucht kein bestimmtes Arbeitsverzeichnis.

> **Immer der volle PHP-Pfad, nie blankes `php`.** Im PATH der Bereitstellungs-
> aktion kann eine Binary liegen, die das System nicht laden kann — Symptom:
> `/lib/x86_64-linux-gnu/libc.so.6: version 'GLIBC_2.38' not found`. Über FPM
> läuft die Domain dann trotzdem, nur der Deploy scheitert. Verfügbare Versionen:
> `ls -d /opt/plesk/php/*/bin/php`.

`migrate --force` ist ausdrücklich für nicht-interaktive Deploys gedacht (`--force`
unterdrückt nur die Sicherheitsabfrage in Produktion, es erzwingt nichts anderes).
Die Migrationen hier sind additiv und idempotent — ein erneuter Lauf ist folgenlos.

> **Stille Bereitstellung heißt Erfolg.** Ohne Ausgabe hatte Composer nichts zu
> tun und `migrate` ist durchgelaufen. Läuft der Deploy dagegen nur als Git-Pull
> (Composer/Migrate scheitern), ist der Code neu und das Schema alt — die App
> startet weiter, weil `vendor/` liegen bleibt, und der Fehler zeigt sich erst
> beim Schreiben als „Unknown column …". Nach Schema-Änderungen deshalb einmal
> `artisan migrate:status` prüfen, statt nur die Seite aufzurufen.

Optional danach (Performance; nur wenn `.env` stabil ist — bei `.env`-Änderung
greift beim nächsten Deploy automatisch wieder `optimize:clear`):

```sh
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan filament:cache-components
```

> Composer lässt sich alternativ über die **Plesk-Composer-Oberfläche** fahren.
> Dort als Verzeichnis `RFID_Zeiterfassung` angeben, nicht das Domain-Root —
> sonst: „Composer could not find a composer.json file".

> **Einzelne Befehle ohne SSH** (z. B. `migrate` nachziehen, wenn ein Deploy
> ausgefallen ist): Plesk → *Geplante Aufgaben* → „Befehl ausführen", einmal
> laufen lassen, Ausgabe ansehen, Aufgabe löschen. Läuft nicht im Chroot und
> braucht keinen freigegebenen SSH-Zugang.

**`.env` vor dem ersten Deploy** per Dateimanager anlegen (aus
`.env.production.example`) — sonst schlägt `migrate` beim ersten Lauf fehl.
`.env` ist nicht in Git.

**Geplante Aufgaben (Cron) → jede Minute:**

```sh
php /var/www/vhosts/arbeitszeit.kaffeeteam.de/httpdocs/RFID_Zeiterfassung/artisan schedule:run
```

(Treibt den nächtlichen `worktime:recalc` und den jährlichen `holidays:sync`.)

## OAuth-Schlüssel für die KI-Schnittstelle

Die MCP-Schnittstelle meldet Assistenten über OAuth an. Dafür braucht Passport
ein Schlüsselpaar, das **einmalig je Installation** erzeugt wird:

```bash
php artisan passport:keys
```

Es landet als `storage/oauth-private.key` und `storage/oauth-public.key` und
gehört nicht ins Repository — `/storage/*.key` in der `.gitignore` hält es
draußen. Der Webserver muss beide Dateien lesen können (600 oder 640, Eigentümer
der Webserver-Benutzer).

> **Fehlen sie, scheitert der Login mit `LogicException: Invalid key supplied`**
> aus `league/oauth2-server` — eine Meldung, die nicht verrät, was fehlt. Unter
> *Einstellungen → KI-Schnittstelle* steht deshalb, ob die Schlüssel vorliegen.
> Dort zuerst nachsehen, bevor man den Fehler sucht.

Die Schlüssel überstehen ein Deployment, solange `storage/` nicht mitgelöscht
oder neu angelegt wird. Wird die Installation umgezogen, nimmt man sie mit —
neu erzeugte machen alle bereits erteilten Zugriffstoken ungültig, und die
Assistenten müssen sich erneut anmelden.

### Ohne Dateien: Schlüssel in die `.env`

Dateien sind nur der Rückfall. Stehen `PASSPORT_PRIVATE_KEY` und
`PASSPORT_PUBLIC_KEY` in der Umgebung, nimmt Passport die und rührt `storage/`
nicht an. Das ist der ruhigere Weg überall dort, wo das Verzeichnis nicht
beschreibbar ist, bei jeder Bereitstellung neu entsteht oder der Pfad nicht
stimmt:

```bash
php artisan passport:keys-env --generate
```

Der Befehl gibt die beiden Zeilen fertig aus (Zeilenumbrüche als `\n`, so
verlangt es eine `.env`). Nach dem Eintragen `php artisan config:clear`, und
bei gecachter Konfiguration `config:cache` erneut — sonst gilt der alte Stand
weiter. Der private Schlüssel ist dann wie das Datenbankpasswort zu behandeln.

*Einstellungen → KI-Schnittstelle* zeigt an, welcher der beiden Wege gerade
greift, und bei Dateien auch, ob das Verzeichnis überhaupt beschreibbar ist.

## Schema-Update ohne SSH

Wo `php artisan migrate --force` nicht läuft, liegt das passende SQL unter
`database/manual/` — eine Datei je Stand, erzeugt aus den Migrationen, samt der
Einträge für die `migrations`-Tabelle. Vorher sichern; MySQL rollt DDL nicht
zurück.

`passport:keys` lässt sich dagegen nicht durch SQL ersetzen. Wo kein SSH
vorhanden ist, hilft die Plesk-Oberfläche: *PHP-Composer & npm → Skripte*
führt einzelne artisan-Befehle aus.

## Bei jedem weiteren Deploy

1. Code aktualisieren (Git-Pull/FTP).
2. `composer install --no-dev --optimize-autoloader`
3. `php artisan migrate --force`
4. Falls Config/Routes gecacht werden: `php artisan optimize:clear` und ggf.
   neu cachen. (Ohne Caching liest die App `.env` pro Request — auf Shared
   Hosting unkritisch.)
5. `php artisan migrate:status` — es darf nichts „Pending" übrig sein.

> Läuft nur der Git-Pull (ohne Composer/Migrate), ist der Code neu und das Schema
> alt. Die App startet trotzdem, weil `vendor/` vom letzten erfolgreichen Deploy
> liegen bleibt — der Fehler zeigt sich erst beim Schreiben („Unknown column …").
> `php artisan migrate --force` lässt sich in dem Fall gefahrlos einzeln
> nachziehen; es braucht nur ein vorhandenes `vendor/`, keinen Composer-Lauf.

## Nach dem Deploy testen

- **Geräte-API** (RFID-Leser!): `https://arbeitszeit.kaffeeteam.de/getdata.php?device_token=<16hex>&card_uid=<uid>`
  muss Klartext (`login…`/`logout…`/`Error:…`) liefern. `/getdata.php` ist jetzt
  eine Laravel-Route (keine Datei mehr) — über Apache `.htaccess` wird das auf
  `index.php` umgeschrieben. Unbedingt prüfen, damit die Stempeluhren weiterlaufen.
- **Panel-Login** unter `/admin` mit einem bestehenden Admin-Konto.
- **Favicon** und Assets laden (relative Pfade via `ASSET_URL=/`).
