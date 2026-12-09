<?php

namespace App\Services;

use App\Models\Todo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * "A site visit, booking or loss happened between these dates", defined once.
 *
 * The reports' HISTORY rule — `todos.outcome_stage` with `completed_at` in the
 * window — for the three outcomes the leads report counts in its Site visits,
 * Bookings and Lost columns. The report counts with it and the Leads page's
 * "activity" date basis lists with it, so a row's numbers and the list it
 * opens can never be two readings of two queries.
 */
class LeadOutcomeEvents
{
    /** The three history counts every leads-report row carries, in column order. */
    public const STAGES = ['site_visit_done', 'booking_done', 'lost'];

    /**
     * Every follow-up that recorded one of those outcomes in the window. A
     * lead may appear more than once: count or match it by distinct lead_id.
     */
    public function between(Carbon $from, Carbon $to): Builder
    {
        return Todo::query()
            ->whereIn('todos.outcome_stage', self::STAGES)
            ->whereBetween('todos.completed_at', [$from, $to]);
    }

    /**
     * Narrow a leads query to the leads created in the window OR with one of
     * those outcomes in it: every lead behind a leads-report row's numbers.
     */
    public function createdOrReachedBetween(Builder $leads, Carbon $from, Carbon $to): Builder
    {
        return $leads->where(fn (Builder $q) => $q
            ->whereBetween('leads.created_at', [$from, $to])
            ->orWhereIn('leads.id', $this->between($from, $to)->select('todos.lead_id')));
    }
}
