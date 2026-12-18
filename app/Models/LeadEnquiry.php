<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer who is already a lead, enquiring again — written by
 * IncomingLeadService for every repeat enquiry on a lead that is not deleted.
 *
 * Open until somebody logs a follow-up on the lead after it arrived; then
 * `handled_at` and `handled_by` are stamped on every open row of that lead
 * at once — see markHandled().
 */
class LeadEnquiry extends Model
{
    protected $guarded = [];

    protected $casts = [
        'enquired_at' => 'datetime',
        'handled_at' => 'datetime',
        'reopened' => 'boolean',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Not yet followed up. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('handled_at');
    }

    /**
     * Close every open enquiry on this lead that arrived before now: a
     * follow-up has just been logged on it.
     *
     * @return int how many were closed
     */
    public static function markHandled(int $leadId, ?int $userId): int
    {
        return static::where('lead_id', $leadId)
            ->open()
            ->where('enquired_at', '<=', now())
            ->update(['handled_at' => now(), 'handled_by' => $userId]);
    }
}
