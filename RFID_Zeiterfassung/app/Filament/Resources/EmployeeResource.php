<?php

namespace App\Filament\Resources;

use App\Filament\Resources\EmployeeResource\Pages;
use App\Filament\Resources\EmployeeResource\RelationManagers;
use App\Models\Employee;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Hash;

class EmployeeResource extends Resource
{
    protected static ?string $model = Employee::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = 'Personal';

    protected static ?string $navigationLabel = 'Mitarbeiter';

    protected static ?string $modelLabel = 'Mitarbeiter';

    protected static ?string $pluralModelLabel = 'Mitarbeiter';

    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Konto')->schema([
                Forms\Components\TextInput::make('name')->label('Name')->required(),
                Forms\Components\TextInput::make('email')->label('E-Mail')->email()->required()
                    ->unique(ignoreRecord: true),
                Forms\Components\TextInput::make('password')->label('Passwort')->password()
                    ->revealable()
                    ->dehydrated(fn ($state) => filled($state))
                    ->dehydrateStateUsing(fn ($state) => Hash::make($state))
                    ->required(fn (string $operation) => $operation === 'create')
                    ->helperText('Beim Bearbeiten leer lassen, um das Passwort zu behalten.'),
                Forms\Components\Select::make('role')->label('Rolle')
                    ->options([
                        Employee::ROLE_EMPLOYEE => 'Mitarbeiter',
                        Employee::ROLE_SUPERVISOR => 'Vorgesetzter',
                        Employee::ROLE_HR => 'Personal (HR)',
                        Employee::ROLE_ADMIN => 'Administrator',
                    ])
                    ->default(Employee::ROLE_EMPLOYEE)
                    ->required(),
                Forms\Components\Toggle::make('is_active')->label('Aktiv')->default(true),
            ])->columns(2),
            Forms\Components\Section::make('Details')->schema([
                Forms\Components\TextInput::make('personnel_number')->label('Personalnummer'),
                Forms\Components\Select::make('supervisor_id')->label('Vorgesetzter')
                    ->options(fn (?Employee $record) => Employee::query()
                        ->whereIn('role', [Employee::ROLE_SUPERVISOR, Employee::ROLE_HR, Employee::ROLE_ADMIN])
                        ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))
                        ->orderBy('name')->pluck('name', 'id'))
                    ->searchable()
                    ->helperText('Nur Vorgesetzte, Personal oder Admins wählbar.'),
                Forms\Components\Select::make('gender')->label('Geschlecht')
                    ->options(['Male' => 'Männlich', 'Female' => 'Weiblich', 'None' => 'Keine Angabe']),
                Forms\Components\TextInput::make('calendar_id')->label('Google Kalender-ID'),
            ])->columns(2),
            Forms\Components\Section::make('Stempeln ohne Karte')
                ->description('Für alle, die ihren Chip vergessen haben oder noch keinen '
                    .'besitzen: am Leser den Namen aus einer Liste wählen und mit einer PIN '
                    .'bestätigen. Nur freigeschaltete Personen stehen in dieser Liste, und '
                    .'ohne gesetzte PIN bleibt die Freigabe wirkungslos — sonst könnte dort '
                    .'jeder für jeden stempeln. So entstandene Zeiten sind im Zeiten-Log als '
                    .'„Namensliste" gekennzeichnet.')
                ->schema([
                    Forms\Components\Toggle::make('kiosk_enabled')
                        ->label('Darf ohne Karte stempeln')
                        ->live(),
                    Forms\Components\TextInput::make('kiosk_pin')
                        ->label('PIN')
                        ->password()
                        ->revealable()
                        ->numeric()
                        ->minLength(4)
                        ->maxLength(8)
                        ->helperText(fn (?Employee $record) => filled($record?->kiosk_pin)
                            ? 'Eine PIN ist gesetzt. Zum Ändern eine neue eintragen, sonst leer lassen.'
                            : 'Vier bis acht Ziffern. Wird verschlüsselt gespeichert und ist '
                                .'danach nicht mehr einsehbar.')
                        // Leer gelassen heißt "unverändert", nicht "löschen" —
                        // sonst verlöre ein Speichern der Stammdaten die PIN.
                        ->dehydrated(fn (?string $state) => filled($state))
                        ->required(fn (Forms\Get $get, ?Employee $record) => $get('kiosk_enabled')
                            && blank($record?->kiosk_pin))
                        ->visible(fn (Forms\Get $get) => (bool) $get('kiosk_enabled')),
                ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('email')->label('E-Mail')->searchable(),
                Tables\Columns\TextColumn::make('personnel_number')->label('Pers.-Nr.')->toggleable(),
                // Nachweis der Mitwirkungsobliegenheit: ohne Belehrung und
                // Kenntnisnahme kann gesetzlicher Urlaub nicht verfallen.
                Tables\Columns\TextColumn::make('vacation_notice')->label('Urlaubshinweis')
                    ->state(function (Employee $r) {
                        $notice = $r->vacationNoticeFor((int) now()->year);
                        if ($notice === null) {
                            return 'offen';
                        }

                        return $notice->acknowledged()
                            ? 'bestätigt '.$notice->acknowledged_at->format('d.m.Y')
                            : 'gezeigt '.$notice->notified_at->format('d.m.Y');
                    })
                    ->badge()
                    ->color(fn (Employee $r) => match (true) {
                        $r->vacationNoticeFor((int) now()->year)?->acknowledged() => 'success',
                        $r->vacationNoticeFor((int) now()->year) !== null => 'warning',
                        default => 'gray',
                    })
                    ->toggleable(),
                Tables\Columns\IconColumn::make('kiosk_enabled')->label('Ohne Karte')
                    ->boolean()
                    ->tooltip(fn (Employee $r) => $r->canStampWithoutCard()
                        ? 'Darf über die Namensliste stempeln'
                        : ($r->kiosk_enabled ? 'Freigeschaltet, aber ohne PIN — wirkungslos' : null))
                    ->color(fn (Employee $r) => $r->canStampWithoutCard() ? 'success'
                        : ($r->kiosk_enabled ? 'warning' : 'gray'))
                    ->toggleable(),
                Tables\Columns\TextColumn::make('role')->label('Rolle')->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        Employee::ROLE_ADMIN => 'Administrator',
                        Employee::ROLE_HR => 'Personal',
                        Employee::ROLE_SUPERVISOR => 'Vorgesetzter',
                        default => 'Mitarbeiter',
                    })
                    ->color(fn (string $state) => match ($state) {
                        Employee::ROLE_ADMIN => 'danger',
                        Employee::ROLE_HR => 'warning',
                        Employee::ROLE_SUPERVISOR => 'info',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('cards_count')->label('Karten')->counts('cards'),
                Tables\Columns\IconColumn::make('is_active')->label('Aktiv')->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('role')->label('Rolle')->options([
                    Employee::ROLE_EMPLOYEE => 'Mitarbeiter',
                    Employee::ROLE_SUPERVISOR => 'Vorgesetzter',
                    Employee::ROLE_HR => 'Personal',
                    Employee::ROLE_ADMIN => 'Administrator',
                ]),
                Tables\Filters\TernaryFilter::make('is_active')->label('Aktiv'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\CardsRelationManager::class,
            RelationManagers\ContractsRelationManager::class,
            RelationManagers\AbsencesRelationManager::class,
            RelationManagers\BalanceAdjustmentsRelationManager::class,
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->canManagePeople() ?? false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmployees::route('/'),
            'create' => Pages\CreateEmployee::route('/create'),
            'edit' => Pages\EditEmployee::route('/{record}/edit'),
        ];
    }
}
