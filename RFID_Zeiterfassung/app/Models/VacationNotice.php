<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nachweis, dass über den Resturlaub belehrt wurde — und ob die Person es
 * zur Kenntnis genommen hat.
 *
 * Erst dieser Nachweis macht einen Verfall des gesetzlichen Urlaubs überhaupt
 * möglich (Rechtsprechung zu § 7 Abs. 3 BUrlG). Die Zahlen sind festgehalten,
 * nicht nachgerechnet: eine Belehrung muss auch später zeigen, worüber belehrt
 * wurde.
 */
class VacationNotice extends Model
{
    protected $fillable = [
        'employee_id', 'year', 'remaining_days', 'statutory_days', 'extra_days',
        'deadline', 'notified_at', 'acknowledged_at',
    ];

    protected $casts = [
        'year' => 'integer',
        'remaining_days' => 'float',
        'statutory_days' => 'float',
        'extra_days' => 'float',
        'deadline' => 'date',
        'notified_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function acknowledged(): bool
    {
        return $this->acknowledged_at !== null;
    }

    /** Die Kenntnisnahme festhalten; eine zweite ändert nichts. */
    public function acknowledge(): void
    {
        if ($this->acknowledged()) {
            return;
        }

        $this->acknowledged_at = Carbon::now();
        $this->save();
    }
}
