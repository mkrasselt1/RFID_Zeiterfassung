<?php

namespace App\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ein Eintrag im Änderungsprotokoll der Stempelungen (siehe UserLogObserver). */
class UserLogChange extends Model
{
    public const UPDATED_AT = null;

    public const ACTION_CREATED = 'created';

    public const ACTION_UPDATED = 'updated';

    public const ACTION_DELETED = 'deleted';

    public const ACTIONS = [
        self::ACTION_CREATED => 'Angelegt',
        self::ACTION_UPDATED => 'Geändert',
        self::ACTION_DELETED => 'Gelöscht',
    ];

    public const CHANNEL_PANEL = 'panel';

    public const CHANNEL_API = 'api';

    /** Aus dem Abgleich mit dem Google Kalender übernommen. */
    public const CHANNEL_CALENDAR = 'calendar';

    public const CHANNELS = [
        self::CHANNEL_PANEL => 'Panel',
        self::CHANNEL_API => 'Admin-API',
        self::CHANNEL_CALENDAR => 'Kalender-Abgleich',
    ];

    protected $fillable = [
        'user_log_id', 'employee_id', 'action', 'before', 'after', 'changed_by', 'channel', 'reason',
    ];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
        'created_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'changed_by');
    }

    // --- Grund und Kanal einer Änderung ----------------------------------
    //
    // Der `UserLogObserver` schreibt das Protokoll von selbst, sobald eine
    // Stempelung gespeichert wird — er hat nur keine Ahnung, warum. Diese zwei
    // Werte sind der Zettel, den ein Aufrufer ihm dafür hinlegt.

    private static ?string $reason = null;

    private static ?string $channel = null;

    /**
     * Alles, was `$work` an Stempelungen ändert, mit Grund und Kanal versehen.
     *
     * Bewusst ein Rahmen statt eines Parameters an jeder Speicherstelle: der
     * Abgleich schreibt über ganz normale `save()`- und `create()`-Aufrufe, und
     * das soll so bleiben — eine zweite Schreibroutine neben dem Protokoll wäre
     * genau das, was ein Änderungsprotokoll wertlos macht.
     *
     * Der vorherige Zettel wird gemerkt und zurückgelegt, damit verschachtelte
     * Aufrufe sich nicht gegenseitig den Grund wegnehmen.
     */
    public static function because(string $reason, string $channel, Closure $work): mixed
    {
        $previousReason = self::$reason;
        $previousChannel = self::$channel;

        self::$reason = $reason;
        self::$channel = $channel;

        try {
            return $work();
        } finally {
            self::$reason = $previousReason;
            self::$channel = $previousChannel;
        }
    }

    public static function currentReason(): ?string
    {
        return self::$reason;
    }

    public static function currentChannel(): ?string
    {
        return self::$channel;
    }
}
