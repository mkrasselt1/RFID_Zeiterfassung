<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\ManagerOnly;
use App\Models\Setting;
use App\Services\BalanceFormat;
use App\Services\GoogleCalendarApi;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Hash;

/**
 * App settings (operator info, timezone, Google OAuth) plus the admin's own
 * profile/password. Replaces the legacy Settings.php + the config.php editor.
 */
class ManageSettings extends Page implements HasForms
{
    use InteractsWithForms;
    use ManagerOnly;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Einstellungen';

    protected static ?string $title = 'Einstellungen';

    protected static ?int $navigationSort = 5;

    protected static string $view = 'filament.pages.manage-settings';

    public ?array $data = [];

    public function mount(): void
    {
        $operator = Setting::get('operator', []);
        $google = Setting::get('google', []);
        $admin = auth()->user();

        $this->form->fill([
            'admin_name' => $admin?->name,
            'admin_email' => $admin?->email,
            'admin_pwd_new' => null,
            'timezone' => Setting::get('timezone', 'Europe/Berlin'),
            'holiday_region' => Setting::get('holiday_region', 'DE-SN'),
            'tracking_start' => Setting::get('tracking_start'),
            'overtime_format' => BalanceFormat::current(),
            'show_donation_link' => (bool) Setting::get('show_donation_link', true),
            'device_auth_mode' => \App\Models\Device::authMode(),
            'break_rules' => \App\Models\Contract::globalBreakRules(),
            'balance_tolerance_minutes' => \App\Models\Contract::globalBalanceTolerance(),
            'operator_name' => $operator['name'] ?? '',
            'operator_address' => $operator['address'] ?? '',
            'operator_telephone' => $operator['telephone'] ?? '',
            'operator_email' => $operator['email'] ?? '',
            'google_clientId' => $google['clientId'] ?? '',
            'google_clientSecret' => $google['clientSecret'] ?? '',
            'google_redirectUrl' => $google['redirectUrl'] ?? url('/google/callback'),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Profil')
                    ->schema([
                        TextInput::make('admin_name')->label('Name')->required(),
                        TextInput::make('admin_email')->label('E-Mail')->disabled(),
                        TextInput::make('admin_pwd_new')->label('Neues Passwort')
                            ->password()->minLength(6)->maxLength(25)
                            ->helperText('Leer lassen, um das Passwort nicht zu ändern.'),
                    ])->columns(2),
                Section::make('Allgemein')
                    ->schema([
                        TextInput::make('timezone')->label('Zeitzone')->required()
                            ->helperText('z. B. Europe/Berlin'),
                        \Filament\Forms\Components\Select::make('holiday_region')
                            ->label('Bundesland (Feiertage)')
                            ->options(\App\Services\HolidayService::REGIONS)
                            ->helperText('Gilt für die automatische Feiertags-Berechnung.'),
                        \Filament\Forms\Components\DatePicker::make('tracking_start')
                            ->label('Zeiterfassung aktiv ab')
                            ->helperText('Tage vor diesem Datum bauen kein Soll/Saldo (z. B. Go-Live der Stempeluhren). Leer = keine Grenze.'),
                        \Filament\Forms\Components\Toggle::make('show_donation_link')
                            ->label('Spendenhinweis anzeigen')
                            ->helperText('Dezenter Hinweis am Ende der Seitenleiste, nur für '
                                .'Personal und Administration sichtbar. Das Projekt ist freie '
                                .'Software und bleibt kostenlos — der Hinweis finanziert die '
                                .'Weiterentwicklung und das Hosting für alle, die nicht selbst '
                                .'hosten können.'),
                        \Filament\Forms\Components\Select::make('overtime_format')
                            ->label('Anzeige der Überstunden')
                            ->options(BalanceFormat::FORMATS)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->helperText('Gilt für alle Saldo-Werte: Dashboard, Arbeitszeitkonto, '
                                .'Monatsbericht, PDF und CSV-Export. Ist, Soll und Pause bleiben h:mm.'),
                    ])->columns(2),
                Section::make('KI-Schnittstelle (MCP)')
                    ->description('Erlaubt einem KI-Assistenten, Arbeitszeiten, Urlaub und '
                        .'Abwesenheiten zu lesen — unter <server>/mcp/zeiterfassung. Nur lesend: '
                        .'geändert wird hier nichts. Angemeldet wird sich über den normalen '
                        .'Login; der Assistent sieht danach genau das, was die angemeldete '
                        .'Person auch im Panel sehen darf. Es gibt nichts einzustellen — und '
                        .'kein gemeinsames Token, mit dem jeder alles läse.')
                    ->schema([
                        \Filament\Forms\Components\Placeholder::make('mcp_url')
                            ->label('Adresse für den Assistenten')
                            ->content(fn () => url('/mcp/zeiterfassung')),
                        // Ohne die Schlüssel scheitert der Login mit einem
                        // nackten "Invalid key supplied" aus einer fremden
                        // Bibliothek — das hier sagt vorher, was fehlt.
                        \Filament\Forms\Components\Placeholder::make('mcp_keys')
                            ->label('Zustand')
                            ->content(fn () => new \Illuminate\Support\HtmlString(
                                static::oauthKeyStatus()
                            )),
                    ]),
                Section::make('Anmeldung der Leser')
                    ->description('Wie ein Leser sein Token mitschickt. Im Header ist es '
                        .'besser aufgehoben: in der Adresszeile landet es anschließend in '
                        .'Server- und Proxy-Protokollen. Erst umstellen, wenn alle Leser '
                        .'eine Firmware haben, die den Header beherrscht — sonst sperrt '
                        .'man die eigenen Stempeluhren aus.')
                    ->schema([
                        \Filament\Forms\Components\Radio::make('device_auth_mode')
                            ->label('Erlaubt ist')
                            ->options(\App\Models\Device::AUTH_MODES)
                            ->required(),
                    ]),
                Section::make('Toleranz')
                    ->description('Kleine Tagesabweichungen sollen sich nicht zu einem Saldo '
                        .'aufsummieren. Der Wert ist eine Schwelle, kein Abzug: darunter zählt '
                        .'der Tag als 0, ab dem Wert zählt die Abweichung vollständig. '
                        .'Verträge können ihn überschreiben.')
                    ->schema([
                        TextInput::make('balance_tolerance_minutes')
                            ->label('Toleranz pro Tag (Min.)')
                            ->numeric()->minValue(0)->maxValue(600)->required()
                            ->helperText('0 = aus. Beispiel bei 5: −4 Min. zählen als 0, '
                                .'−5 Min. zählen als −5.'),
                    ]),
                Section::make('Pausen')
                    ->description('Mindestpausen nach Anwesenheitsdauer. Bereits gestempelte Pausen '
                        .'werden angerechnet — abgezogen wird nur der fehlende Rest. Verträge können '
                        .'diese Staffel überschreiben.')
                    ->schema([
                        \Filament\Forms\Components\Repeater::make('break_rules')
                            ->label('Staffel')
                            ->schema([
                                TextInput::make('from_minutes')->label('Ab Arbeitszeit (Min.)')
                                    ->numeric()->required()->minValue(0),
                                TextInput::make('minutes')->label('Pause (Min.)')
                                    ->numeric()->required()->minValue(1),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('Stufe hinzufügen')
                            ->helperText('Gesetzlich (ArbZG §4): ab 360 Min. → 30 Min., ab 540 Min. → 45 Min. '
                                .'Leer = gesetzliche Vorgabe.'),
                    ]),
                Section::make('Betreiber')
                    ->schema([
                        TextInput::make('operator_name')->label('Name'),
                        TextInput::make('operator_address')->label('Adresse'),
                        TextInput::make('operator_telephone')->label('Telefon'),
                        TextInput::make('operator_email')->label('E-Mail')->email(),
                    ])->columns(2),
                Section::make('Google Kalender')
                    ->description('OAuth-Zugangsdaten. Nach dem Speichern über den Button verbinden.')
                    ->schema([
                        TextInput::make('google_clientId')->label('Client ID'),
                        TextInput::make('google_clientSecret')->label('Client Secret')->password()->revealable(),
                        TextInput::make('google_redirectUrl')->label('Redirect URL')
                            ->helperText('Muss in der Google Cloud Console hinterlegt sein.'),
                    ])->columns(2),
            ])
            ->statePath('data');
    }

    /**
     * Sind die OAuth-Schlüssel vorhanden und lesbar?
     *
     * Sie entstehen einmalig mit `php artisan passport:keys` und liegen unter
     * `storage/`. Fehlen sie, antwortet der Login mit einem Serverfehler aus
     * der OAuth-Bibliothek, der nicht verrät, was zu tun ist.
     */
    protected static function oauthKeyStatus(): string
    {
        // Passport nimmt die Schlüssel aus der Umgebung, wenn sie dort stehen,
        // und greift nur sonst zur Datei.
        if (filled(config('passport.private_key')) && filled(config('passport.public_key'))) {
            return '<span style="color:#0ca30c;font-weight:600;">Einsatzbereit.</span> '
                .'Die Schlüssel kommen aus der Umgebung (<code>PASSPORT_PRIVATE_KEY</code>), '
                .'Dateien werden dafür nicht gebraucht.';
        }

        $missing = [];
        $paths = [];
        foreach (['oauth-private.key', 'oauth-public.key'] as $file) {
            $path = \Laravel\Passport\Passport::keyPath($file);
            $paths[] = $path;
            if (! is_file($path)) {
                $missing[] = $file.' (fehlt)';
            } elseif (! is_readable($path)) {
                $missing[] = $file.' (nicht lesbar)';
            }
        }

        if ($missing === []) {
            return '<span style="color:#0ca30c;font-weight:600;">Einsatzbereit.</span> '
                .'Die Schlüsseldateien liegen unter <code>'.e(dirname($paths[0])).'</code>.';
        }

        // Der häufigste Grund, warum `passport:keys` in einer Bereitstellung
        // nichts hinterlässt: das Verzeichnis ist für den ausführenden Benutzer
        // nicht beschreibbar. Das steht hier, statt es raten zu lassen.
        $dir = dirname($paths[0]);
        $writable = is_dir($dir) && is_writable($dir);

        return '<span style="color:#d03b3b;font-weight:600;">Anmeldung nicht möglich.</span> '
            .e(implode(', ', $missing)).'<br>'
            .'Erwartet unter <code>'.e($dir).'</code> — '
            .($writable
                ? 'das Verzeichnis ist beschreibbar, <code>php artisan passport:keys</code> '
                    .'sollte also durchlaufen.'
                : '<strong>dieses Verzeichnis ist nicht beschreibbar</strong>, '
                    .'<code>passport:keys</code> kann dort nichts anlegen.')
            .'<br>Alternative ohne Dateien: <code>php artisan passport:keys-env</code> gibt die '
            .'Schlüssel als Zeilen für die <code>.env</code> aus — dann braucht es weder '
            .'Schreibrechte noch den richtigen Pfad.';
    }

    public function save(): void
    {
        $data = $this->form->getState();

        $admin = auth()->user();
        if ($admin) {
            $admin->name = $data['admin_name'];
            if (! empty($data['admin_pwd_new'])) {
                $admin->password = Hash::make($data['admin_pwd_new']);
            }
            $admin->save();
        }

        Setting::put('timezone', $data['timezone']);
        Setting::put('holiday_region', $data['holiday_region'] ?? 'DE-SN');
        Setting::put('tracking_start', $data['tracking_start'] ?: null);
        Setting::put('overtime_format', $data['overtime_format'] ?? BalanceFormat::DEFAULT);
        Setting::put('show_donation_link', (bool) ($data['show_donation_link'] ?? true));
        Setting::put('device_auth_mode', $data['device_auth_mode'] ?? \App\Models\Device::AUTH_DEFAULT);
        // Das Format ist pro Request gemerkt — sonst zeigt die Seite nach dem
        // Speichern noch die alte Schreibweise.
        BalanceFormat::forget();
        Setting::put('break_rules', \App\Models\Contract::normalizeBreakRules($data['break_rules'] ?? null));
        Setting::put('balance_tolerance_minutes', max(0, (int) ($data['balance_tolerance_minutes'] ?? 0)));
        Setting::put('operator', [
            'name' => $data['operator_name'],
            'address' => $data['operator_address'],
            'telephone' => $data['operator_telephone'],
            'email' => $data['operator_email'],
        ]);

        // Preserve any existing tokens; only overwrite the client config fields.
        $google = Setting::get('google', []);
        $google['clientId'] = $data['google_clientId'];
        $google['clientSecret'] = $data['google_clientSecret'];
        $google['redirectUrl'] = $data['google_redirectUrl'];
        Setting::put('google', $google);

        Notification::make()->title('Einstellungen gespeichert')->success()->send();
    }

    public function connectGoogle()
    {
        return redirect()->away(GoogleCalendarApi::make()->getOAuthUrl());
    }

    public function getGoogleConnected(): bool
    {
        return ! empty(Setting::get('google', [])['refreshToken'] ?? '');
    }
}
