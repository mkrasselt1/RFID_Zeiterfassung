<?php

namespace App\Models;

use App\Observers\UserLogObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An attendance record (legacy `users_logs` table). Open while card_out=0,
 * closed on check-out. Times are stored as the server wrote them.
 *
 * `employee_id` is stamped at check-in and is the authoritative owner of the
 * record: worktime is attributed by it, and name / personnel number are read
 * from the linked employee (the former denormalized `username` / `serialnumber`
 * snapshots were dropped).
 */
#[ObservedBy(UserLogObserver::class)]
class UserLog extends Model
{
    protected $table = 'users_logs';

    public $timestamps = false;

    protected $fillable = [
        'employee_id',
        'card_uid',
        'device_uid',
        'device_dep',
        'checkindate',
        'timein',
        'timeout',
        'calendarEventId',
        'card_out',
        'source',
    ];

    /** Wie die Stempelung entstand. */
    public const SOURCE_CARD = 'card';

    public const SOURCE_KIOSK = 'kiosk';

    /** Nachträglich über die Admin-API eingetragen, z.B. aus alten Stundenzetteln. */
    public const SOURCE_CORRECTION = 'correction';

    /**
     * Aus einem Google-Kalendertermin übernommen.
     *
     * Eigene Quelle und nicht `correction`, weil beides verschieden viel belegt:
     * eine Korrektur hat jemand aus einem Stundenzettel abgetippt, eine
     * Kalender-Übernahme stammt aus einem Termin, den ebenfalls jemand von Hand
     * verschoben haben kann. Wer den Nachweis später prüft, soll das
     * auseinanderhalten können, ohne das Änderungsprotokoll danebenzulegen.
     */
    public const SOURCE_CALENDAR = 'calendar';

    public const SOURCES = [
        self::SOURCE_CARD => 'Karte',
        self::SOURCE_KIOSK => 'Namensliste',
        self::SOURCE_CORRECTION => 'Korrektur',
        self::SOURCE_CALENDAR => 'Kalender',
    ];

    // checkindate is intentionally left uncast: it is stored and compared as a
    // plain 'Y-m-d' string (legacy MySQL DATE), so open-log lookups match.
    protected $casts = [
        'card_out' => 'boolean',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
