# RFID Zeiterfassung (Laravel + Filament)

Re-implementation of the legacy plain-PHP attendance system (`../rfidattendance/`)
as a Laravel 12 + Filament v3 admin panel. The device-facing API is preserved
so existing ESP32 readers keep working without reflashing.

## Stack

- Laravel 12, PHP 8.2+
- Filament v3 admin panel (`/admin`)
- SQLite locally; schema mirrors the legacy MySQL tables (`admin`, `devices`,
  `users`, `users_logs`) so it can point at the existing production database
  with zero data migration.

## Setup

```bash
composer install
cp .env.example .env          # already provided here
php artisan key:generate      # APP_KEY already set in this repo
touch database/database.sqlite
php artisan migrate --seed
php artisan serve             # http://127.0.0.1:8000  ->  /admin
```

Seeded login: **admin@example.de** / **password** (change under *Einstellungen*).

### Using the production MySQL database

Set in `.env` and skip `migrate`/`seed` (the tables already exist):

```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=rfidattendance
DB_USERNAME=...
DB_PASSWORD=...
```

The `admin` table gains one additive nullable column (`remember_token`); run
`php artisan migrate` once against MySQL to add it, or add it manually.

## Device API (unchanged contract)

`GET /getdata.php?device_token=<16 hex>&card_uid=<8–32 hex>` — same params,
responses and status codes as the legacy `getdata.php`.

The token may instead travel as `Authorization: Bearer <16 hex>`, which keeps it
out of server and proxy logs. *Einstellungen → Anmeldung der Leser* decides what
is accepted: both (default), header only, or query only. Switch to header-only
once every reader runs firmware that sends it — otherwise you lock out your own
clocks.

| Result | Status | Body |
|---|---|---|
| Check-in | 200 | `login<username>` |
| Check-out | 200 | `logout<username>` |
| New card learned | 200 | `successful` |
| Card already known (learn mode) | 200 | `available` |
| Any failure | 503 | `Error: <german message>` |

Device modes: `0` = Registrierung (learn cards), `1` = Zeiterfassung (attendance).

### Buffered stampings (`POST /api/v1/stampings`)

For readers that keep stampings while the network is down. Token in the
`Authorization: Bearer` header; the query parameter is not accepted here.

```json
{ "firmware": "2.4", "pending": 3,
  "events": [ { "uid": "17", "card_uid": "DEADBEEF", "at": "2026-10-01T07:03:12+02:00" } ] }
```

Answers with one result per event, in the same order:

```json
{ "server_time": "2026-10-01T07:05:00+02:00",
  "results": [ { "uid": "17", "status": "checkin", "name": "Max Mustermann",
                 "message": "", "duplicate": false } ] }
```

`status` is one of `checkin`, `checkout`, `learned`, `known`, `failed`.

Three things set it apart from the legacy endpoint:

- **Several at once**, so a reader empties its buffer in one request (max 200).
- **The device's own time.** A stamping books when the card was held, not when
  the upload succeeded — without that a buffer would be pointless. `at` may be
  omitted by a reader without a clock; then server time applies. A clock running
  more than five minutes ahead is ignored in favour of server time.
- **Safe to repeat.** Each event carries a `uid`, unique per device. If the
  answer is lost and the reader sends again, nothing is booked twice — the
  stored result comes back with `duplicate: true`. Delivered events are kept in
  `device_events`, which doubles as the log of what each reader reported and how
  long it was offline.

### Stamping without a card (`/api/v1/kiosk/…`)

For anyone who forgot their chip or does not have one yet: pick a name from a
list on the reader and confirm with a PIN. Same bearer token as above.

```
GET  /api/v1/kiosk/employees   → { "employees": [ { "id": 7, "name": "Max Mustermann" } ] }
POST /api/v1/kiosk/stampings   { "employee_id": 7, "pin": "1234" }
                               → { "status": "checkin", "name": "…", "server_time": "…" }
```

Two things keep this from becoming a way to stamp for someone else:

- The list only contains people who are **released for it in the panel and have
  a PIN set** (*Mitarbeiter → Stempeln ohne Karte*). A release without a PIN
  stays inactive. The list carries names and ids, nothing else.
- The **PIN is checked on the server**, never on the device — a four-digit
  number would be recovered from a hash in seconds. Wrong PIN, no release, no
  PIN set and unknown employee all answer the same `403 PIN falsch`, so the
  reader cannot be used to probe who has one. Five wrong attempts per employee
  and device lock it for five minutes.

Because the PIN needs the server, this path does **not** work offline — unlike
the buffered one above. That is deliberate: it is the exception, and whoever has
their chip keeps stamping the way that survives a network outage.

Every stamping made this way is marked `source = kiosk` and shows as
*Namensliste* in the Zeiten-Log, so it stays visible that no card was involved.

## KI-Schnittstelle (MCP)

Ein MCP-Server gibt einem KI-Assistenten **lesenden** Zugriff auf die
Zeiterfassung — gebaut mit `laravel/mcp`, erreichbar unter
`<server>/mcp/zeiterfassung`.

Werkzeuge: `employee-lookup`, `work-time-overview` (max. 62 Tage je Abfrage),
`overtime-balance`, `vacation-balance` und `absence-overview`.

**Nur lesend.** Stempelungen, Abwesenheiten und Saldo-Korrekturen werden hier
nicht geändert — das geschieht im Panel oder über die Admin-API, wo jede
Änderung protokolliert wird.

### Anmeldung über OAuth

Der Assistent schickt die Person durch den normalen Login des Panels (OAuth 2.1
mit PKCE, über `laravel/passport`) und bekommt danach ein Zugriffstoken. Es gibt
**kein gemeinsames Token** zum Eintragen: der Server weiß dadurch, *wer* fragt,
und hält sich an dieselben Regeln wie die Oberfläche.

| | sieht |
|---|---|
| Mitarbeiter, Vorgesetzte | nur die eigenen Zeiten, Urlaub, Abwesenheiten |
| Personal, Administration | alle |

Ohne `employee_id` gilt immer die angemeldete Person selbst — das ist der
häufige Fall („wie viele Überstunden habe ich?"). Eine fremde Kennung wird
abgelehnt, und zwar mit derselben Antwort wie eine unbekannte, damit sich über
die Schnittstelle nicht herausfinden lässt, welche Kennungen vergeben sind. Die
Mitarbeiterliste ist Personal und Administration vorbehalten; wer sie nicht
einsehen darf, bekommt nur die eigene Kennung zurück.

Im Client wird nur die Adresse eingetragen, den Rest handelt der Login aus:

```jsonc
{
  "mcpServers": {
    "zeiterfassung": {
      "type": "http",
      "url": "https://<server>/mcp/zeiterfassung"
    }
  }
}
```

Beim Deployment muss **einmalig** `php artisan passport:keys` laufen (die
Schlüssel liegen unter `storage/` und gehören nicht ins Repository —
`/storage/*.key` in der `.gitignore` fängt sie ab). Die Passport-Tabellen kommen
über `php artisan migrate`.

Die Serveranweisung sagt dem Assistenten ausdrücklich, dass der gesetzliche
Mindesturlaub nicht allein durch Zeitablauf verfällt und eine Verfallsregel nur
den Mehrurlaub betrifft — sonst zieht er aus der Regel den falschen Schluss.

## Employees, contracts, worktime & absences

The app is employee-centric. **Employees log into the same panel**; what they see
is governed by their role (Mitarbeiter / Vorgesetzter / Personal / Administrator).

- **Mitarbeiter (employees)** — central identity; each may hold **several RFID
  cards**. Login accounts live here (the legacy `admin` accounts are migrated in
  automatically, passwords intact). Cards link to an employee via `users.employee_id`.
- **Verträge (contracts)** — per employee with `from`/`to` validity and a
  pluggable expected-worktime model: **hours per week**, **hours per month**,
  **fixed hours per workday**, or **tracking only** (no target). `workdays`
  selects which weekdays count.
- **Arbeitszeitkonto (work_days)** — the delivered-worktime ledger: Ist (worked) /
  Soll (expected) / Saldo per day, **grouped by month with per-month subtotals**
  and a **CSV export** (respects the date/employee filters). Rebuilt from
  attendance + approved absences by `WorktimeService`. Run
  `php artisan worktime:recalc [--days=N|--from=…--to=…]` or use the
  "Neu berechnen" button (schedule it daily in production).
- **Feiertage (holidays)** — a holiday on a contract workday yields Soll = 0
  (paid, no negative balance), costs no vacation day, and is excluded from the
  monthly workday count. **Halbe Tage** (toggle *Halber Arbeitstag*) halve the
  Soll and cost half a vacation day instead: Heiligabend and Silvester are added
  that way by the import, since neither is a statutory holiday. Untick the
  option in the import dialog (or pass `--no-half-days`) to skip them; existing
  entries on those dates are never overwritten.
  Auto-imported per Bundesland via `spatie/holidays` (configure the Bundesland
  under *Einstellungen*; import with the "Feiertage importieren" button or
  `php artisan holidays:sync --year=YYYY`), and manually editable. Recompute the
  ledger afterwards.
- **Arbeitszeitnachweis** — per-employee monthly report (panel page + PDF
  download). Shows summary (Soll/Ist/Saldo, Saldo gesamt, Resturlaub) and a
  daily breakdown rendered as **full 7-day week blocks (Mon–Sun)** with weekly
  subtotals; missing/adjacent-month days are shown so weeks stay complete.
  Employees see their own; HR/Admin pick any employee. Built from the shared
  `WorktimeReport` service; PDF via `barryvdh/laravel-dompdf`.
- **Zeitkorrektur** — HR/Admin can edit or add raw stampings under
  *Roh-Stempelungen* (e.g. when someone forgets to clock out: set the time and
  tick "Ausgecheckt"). Saving/deleting a correction recomputes that day's ledger.
- **Abwesenheiten (absences)** — Urlaub / Krank / Unbezahlt / Überstundenabbau,
  filed in advance by employees and approved/rejected by HR/Admin (single step).
  Approval recomputes the affected ledger days. Vacation counts against the
  contract's yearly entitlement; overtime reduction draws from the saldo.
  Days are counted as **contract workdays**, public holidays excluded: Saturday
  through Friday on a Mon–Fri contract costs five days, not seven. A half day
  only applies to a single-day request.
- **Saldo-Korrekturen (balance adjustments)** — manual corrections booked
  *alongside* the ledger, never into it (see below). The overtime counter is the
  sum of both, so the history stays exactly as it was recorded.

Roles & access: employees see only their own absences and work-days and the
check-in/out screen; Mitarbeiter/Verträge/Geräte/Karten/Roh-Stempelungen/
Einstellungen/Anlernen are HR/Admin only. The dashboard shows each user their
vacation balance, overtime saldo and this week's Ist/Soll.

Seeded logins: **admin@example.de** (Administrator) and **max@example.de**
(Mitarbeiter, two cards + a contract) — both password **password**.

### Resetting an overtime balance (e.g. at year end)

Legacy balances carried over from a previous system, or an agreed cut-off at the
turn of the year, are booked as a correction. The ledger itself is read-only by
design — it is the computed result of stampings and contract — so corrections
sit next to it and the counter adds the two together.

1. *Mitarbeiter* → open the employee → tab **Saldo-Korrekturen**.
2. **Saldo setzen** → pick the **Stichtag** (defaults to January 1st). The form
   shows the current balance as of that date.
3. Enter the **Zielsaldo in Stunden** (`0` starts the counter from zero) and a
   reason, then **Differenz buchen**.

The difference is computed against the balance *including* corrections already
booked, so running it twice does not deduct twice — the second run reports
"Nichts zu tun". Single corrections can also be booked by hand via
*Korrektur buchen*; all of them are listed with date, amount, reason and author,
and can be edited or deleted.

The booking date decides where the correction lands: **January 1st** counts into
the new year (the old year's carryover stays visible and is offset by the year
balance), **December 31st** disappears into the carryover instead. Pick whichever
matches how you want the Nachweis to read.

> Do **not** use *Einstellungen → "Zeiterfassung aktiv ab"* for this. That is a
> one-off go-live cut-off: `WorktimeService::recalculateDay()` **deletes** ledger
> rows before that date, which would empty out the Arbeitszeitnachweis for every
> earlier month, not just the balance.

## Panel features

- **Benutzer** — RFID cardholders; register newly-learned cards, edit details,
  link a Google calendar.
- **Karte anlernen** — enroll a card by tapping it via WebNFC. Chrome on Android
  only, and the page must be served over HTTPS (or `localhost`) — a LAN IP over
  plain HTTP will not expose NFC. The UID is normalized to the firmware format
  (uppercase hex, no separators) so browser- and reader-enrolled cards match.
- **Leser** — reader devices; mode toggle, regenerate token.
- **Zeiten-Log** — attendance records with date/department/user filters,
  timezone-converted times, worked-duration column and CSV export.
- **Ein-/Auschecken** — web check-in/out for the logged-in admin's own card.
- **Kalender-Abgleich** — zweiseitige Gegenüberstellung von Stempelungen und
  Google-Terminen mit Richtungsauswahl je Zeile; siehe *Kalender-Abgleich* unten.
- **Einstellungen** — operator info, timezone, Google OAuth client + connect,
  and admin profile/password.

## Unterstützen

Freie Software, kostenlos nutzbar. Spenden tragen die Weiterentwicklung und das
Hosting für Betriebe, die nicht selbst hosten können:
**[paypal.me/krasm](https://paypal.me/krasm)**. Im Panel steht dazu ein dezenter
Hinweis am Ende der Seitenleiste — nur für Personal/Administration sichtbar und
unter *Einstellungen → Allgemein* abschaltbar.

## Google Calendar

OAuth config lives in the `settings` table (no more on-disk `config.php`).
Enter the client ID/secret under *Einstellungen*, set the redirect URL to
`<app-url>/google/callback`, then click **Mit Google verbinden**. Check-in/out
creates and updates "Arbeitszeit" events on the cardholder's selected calendar.

### Kalender-Abgleich (*Zeiterfassung → Kalender-Abgleich*)

Die Anbindung oben ist eine Einbahnstraße: beim Einstempeln entsteht ein Termin,
beim Ausstempeln wird er verlängert, die Termin-ID landet in
`users_logs.calendarEventId`. Wird der Termin danach **im Kalender** verschoben,
verlängert oder gelöscht, erfährt die Zeiterfassung davon nichts — und eine
nachträglich korrigierte Stempelzeit bleibt im Kalender unsichtbar. Beide Seiten
driften auseinander, ohne dass es auffällt.

Der Abgleich stellt beide Stände nebeneinander, wie man es von FreeFileSync
kennt: links die Zeiterfassung, rechts der Google Kalender, dazwischen die
erkannte Abweichung und eine Richtung je Zeile — **nach links übernehmen**,
**nach rechts übernehmen** oder **nichts tun**. Nichts wird automatisch
geschrieben; erst *Ausgewähltes übernehmen* führt die gewählten Zeilen aus.
Die Seite ist Personal und Administration vorbehalten.

#### Wie eine Abweichung erkannt wird

1. **Anker** — `users_logs.calendarEventId` ist die Verbindung, die diese
   Software beim Einstempeln selbst geschrieben hat. Wo sie steht, ist die
   Zuordnung sicher.
2. **Vermutung** — was übrig bleibt, wird über gleichen Tag und überschneidende
   Zeiten gepaart, wobei ein Termin mit „Arbeitszeit" im Betreff jedem fremden
   vorgeht. Solche Zeilen sind als **unsicher** gekennzeichnet und werden nie
   vorbelegt: eine Besprechung sieht aus wie die Arbeitszeit, in der sie liegt.

Verglichen wird auf die Minute (Toleranz: 1 Minute, über die Einstellung
`calendar_sync_tolerance_minutes` änderbar). Stempelzeiten stehen als Ortszeit in
der Datenbank, Google antwortet mit Zeitzonen-Versatz — umgerechnet wird in die
unter *Einstellungen* gewählte Zeitzone.

#### Was die Richtungen bedeuten

| Fall | ← nach links | nach rechts → |
|---|---|---|
| Zeiten weichen ab | Stempelzeit auf den Termin setzen | Termin auf die Stempelzeit setzen |
| Stempelung ohne Termin | *nicht angeboten* | Termin anlegen |
| Termin im Kalender gelöscht | toten Verweis lösen (Zeiten bleiben) | Termin neu anlegen |
| Arbeitszeit-Termin ohne Stempelung | Stempelung anlegen (`source = calendar`) | Termin löschen |
| fremder Termin ohne Stempelung | Stempelung anlegen | *nicht angeboten* |
| Verweis nicht auflösbar | *nicht angeboten* | *nicht angeboten* |

Zwei Regeln tragen diese Tabelle:

- **Aus einem fehlenden Termin folgt nie das Löschen einer Stempelung.** Die
  Zeiterfassung ist der führende Beleg für Arbeitszeit; wer seinen Kalender
  aufräumt, darf damit keinen Nachweis beseitigen. Diese Richtung wird gar nicht
  erst angeboten.
- **Gelöscht wird im Kalender nur, was diese Software erkennbar selbst angelegt
  hat** (Betreff enthält „Arbeitszeit"). Fremde Termine bleiben unangetastet,
  auch wenn sie in der Arbeitszeit liegen.

Ein Verweis, zu dem im gelesenen Zeitraum kein Termin liegt, wird einmal gezielt
bei Google nachgefragt (`events.get`): nur so ist ein **gelöschter** von einem
**aus dem Zeitraum heraus verschobenen** Termin zu unterscheiden. Bleibt das
offen, wird bewusst nichts angeboten — ein „Termin neu anlegen" würde ihn sonst
doppelt in den Kalender setzen.

#### Nachvollziehbarkeit

Jede Änderung an einer Stempelung läuft über das bestehende Änderungsprotokoll
(*Zeiterfassung → Änderungsprotokoll*), mit dem Kanal **Kalender-Abgleich** und
einem **Grund**, der die Termin-Nummer nennt und vermerkt, wenn die Zuordnung nur
geraten war. Eine aus einem Termin neu angelegte Stempelung trägt
`users_logs.source = 'calendar'` und ist damit von einer Karten-Stempelung
(`card`), einer über die Namensliste (`kiosk`) und einer API-Korrektur
(`correction`) unterscheidbar.

#### Grenzen

- **Kein Hintergrundlauf, keine Automatik.** Ein Dienst, der nachts Stempelzeiten
  aus Kalenderterminen zieht, würde genau die Beweiskraft aufweichen, für die
  eine Zeiterfassung da ist. Der Abgleich ist Handarbeit und soll es bleiben.
- **Zeitbudget statt Fortschrittsbalken.** Laden und Übernehmen laufen in
  Abschnitten (je ~12 bzw. ~15 Sekunden, unter dem 30-Sekunden-Limit der Seite),
  wie die Neuberechnung des Arbeitszeitkontos. Reicht es nicht, sagt die Seite,
  wie weit sie kam; ein weiterer Klick setzt dort an. Für große Zeiträume mit
  vielen Mitarbeitern lieber in Monatsschritten vorgehen.
- **Ein nicht lesbarer Kalender wird gemeldet, nicht als leer behandelt.** Sonst
  stünde jede Stempelung als eine ohne Termin da und ließe sich zum Anlegen
  anbieten — Doppelungen im Kalender wären die Folge.
- **Ganztägige Termine** tragen keine Uhrzeit und werden nur angezeigt, nicht
  verglichen.
- **Offene Stempelungen** (noch nicht ausgestempelt) werden nur am Beginn
  verglichen; ein Termin ohne Ende schließt sie nicht.
- **Serien** werden über `singleEvents` in Einzeltermine aufgelöst.
- Wurde eine Stempelung zwischen Vergleich und Übernahme von jemand anderem
  geändert, wird die Zeile übersprungen statt überschrieben — dann neu
  vergleichen.
- `GoogleCalendarApi::ListCalendarEvents()` beherrscht auch `updatedMin` und
  `syncToken` (Fortschreibung). Die Seite nutzt bewusst das volle Zeitfenster:
  eine Gegenüberstellung will den ganzen Zeitraum sehen, nicht nur das zuletzt
  Bewegte. Die Parameter stehen für Aufrufer bereit, die einen billigen Delta-Lauf
  brauchen.
