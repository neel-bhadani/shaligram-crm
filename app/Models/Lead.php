<?php

namespace App\Models;

use App\Support\CrmTaxonomy;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Lead extends Model
{
    use SoftDeletes;

    /**
     * The milestones the leads report counts as history and the Leads page can
     * date by — see scopeReachedStageBetween(). In report column order.
     */
    public const REACHED_STAGES = ['site_visit_done', 'booking_done', 'lost'];

    protected $guarded = [];

    protected $casts = [
        'stage_changed_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'booking_date' => 'date',
        'whatsapp_opted_out_at' => 'datetime',
        'residence_types' => 'array',
        'preferred_floors' => 'array',
    ];

    /**
     * The customer asked not to be messaged on WhatsApp. Bulk and automatic
     * sends skip them, always; a single send by hand still can, after a
     * warning.
     */
    public function hasOptedOutOfWhatsApp(): bool
    {
        return $this->whatsapp_opted_out_at !== null;
    }

    protected $appends = ['full_name', 'days_in_stage'];

    /* ---------------- relationships ---------------- */
    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The firm or broker this lead came through, when it came through one.
     *
     * Null on every lead created before channel partners existed, and on every
     * lead whose source is not `broker`. `broker_name` is the fallback for the
     * first of those — see getBrokerLabelAttribute().
     */
    public function channelPartner()
    {
        return $this->belongsTo(ChannelPartner::class);
    }

    public function todos()
    {
        return $this->hasMany(Todo::class);
    }

    public function pendingTodo()
    {
        return $this->hasOne(Todo::class)->where('status', 'pending');
    }

    public function completedTodos()
    {
        return $this->hasMany(Todo::class)
            ->where('status', 'completed')
            ->oldest('completed_at');
    }

    /* ---------------- accessors ---------------- */
    /**
     * Built from the parts that are actually there, not from a template with
     * holes in it: interpolating an empty `middle_name` leaves the two spaces
     * around it, and trim() only takes off the outer ones.
     */
    public function getFullNameAttribute(): string
    {
        $parts = array_filter(
            [$this->first_name, $this->middle_name, $this->last_name],
            fn ($part) => trim((string) $part) !== '',
        );

        return implode(' ', array_map(fn ($part) => trim((string) $part), $parts));
    }

    /**
     * Null means "no answer", never "zero days": a terminal lead has stopped
     * moving, and a constrained select that leaves `stage_changed_at` and
     * `created_at` out reads them as null rather than throwing. Any eager load
     * that carries this appended attribute has to select both columns — see
     * TodoController::index().
     */
    public function getDaysInStageAttribute(): ?int
    {
        if ($this->isTerminal()) {
            return null;
        }
        $since = $this->stage_changed_at ?? $this->created_at;

        return $since ? (int) $since->diffInDays(now()) : null;
    }

    /**
     * Who brought this lead, whichever of the two columns knows.
     *
     * The partner row first, the old free text second. That order is the whole
     * of the migration story: `channel_partner_id` is what new leads write, and
     * `broker_name` is what every lead created before this feature carries and
     * goes on carrying. Nothing matched the old strings to the new rows — see
     * the migration for why guessing at names would put business in the wrong
     * broker's column — so a lead answers with whichever it actually has.
     *
     * Null when the lead did not come through a broker at all.
     *
     * Not appended: it reads a relation, and a list of leads that had not eager
     * loaded it would pay a query a row. The pages that show it load
     * `channelPartner.parent` and ask for it by name.
     */
    public function getBrokerLabelAttribute(): ?string
    {
        if ($this->source !== 'broker') {
            return null;
        }
        $label = $this->channelPartner?->display_label ?? $this->broker_name;

        return $label !== null && $label !== '' ? $label : null;
    }

    /** "3 BHK, 3.5 BHK", or null when none is chosen. Not appended: ask for it by name. */
    public function getResidenceTypeLabelsAttribute(): ?string
    {
        return self::optionLabels('residence_types', $this->residence_types);
    }

    /** "3rd Floor, 4th Floor", or null when none is chosen. Not appended: ask for it by name. */
    public function getPreferredFloorLabelsAttribute(): ?string
    {
        return self::optionLabels('floors', $this->preferred_floors);
    }

    /** @param  list<string>|null  $keys  keys of config("crm.$option") */
    private static function optionLabels(string $option, ?array $keys): ?string
    {
        $labels = config("crm.$option");

        return implode(', ', array_map(fn ($key) => $labels[$key] ?? $key, $keys ?? [])) ?: null;
    }

    public function isTerminal(): bool
    {
        return CrmTaxonomy::isTerminal($this->stage);
    }

    /* ---------------- scopes ---------------- */
    /**
     * The only thing protecting lead privacy.
     * Every lead query in the application must call this.
     *
     * `see_all_leads` rather than a role string, and it is the one permission
     * that changes what a query returns rather than what a button does. An
     * admin resolves it true from config('crm.permission_defaults'), so an
     * admin still sees everything without this method naming the role; a sales
     * manager given the toggle now sees the same rows, and everyone else is
     * scoped to what they own exactly as before.
     *
     * Ownership is not the whole rule for a salesperson: they are tied to
     * project(s) via `project_user`, and a lead they hold outside those
     * projects — only reachable through the "no salesperson staffed" fallback
     * in LeadAssignmentService — is not theirs to see until it is reassigned.
     * Telecallers carry no such tie; they are a single company-wide desk, so
     * ownership alone still answers it for them, exactly as before.
     *
     * Because this is a data boundary and not a UI one, it is the check that
     * has to be right even when every screen above it is wrong. See
     * LeadPolicy::view() for the same rule said again for a single row.
     */
    public function scopeVisibleTo($query, User $user)
    {
        if ($user->can_('see_all_leads')) {
            return $query;
        }

        $query->where('assigned_to', $user->id);

        if ($user->isSalesperson()) {
            $query->whereHas('project.salespeople', fn ($q) => $q->whereKey($user->id));
        }

        return $query;
    }

    /**
     * Leads that reached `$stage` inside the window: at least one follow-up
     * logged with that outcome_stage and completed_at between the two instants.
     * One row per lead however many times it got there, and whatever stage it
     * is in now.
     *
     * This is the reports' HISTORY rule, and the one place it is written: the
     * leads report counts its Site visits, Bookings and Lost columns through
     * it, and the Leads page's "Dates apply to: Reached …" bases list through
     * it, so a number and the list it opens cannot drift apart.
     */
    public function scopeReachedStageBetween($query, string $stage, DateTimeInterface $from, DateTimeInterface $to)
    {
        return $query->whereExists(fn ($q) => $q
            ->from('todos')
            ->whereColumn('todos.lead_id', $this->qualifyColumn('id'))
            ->where('todos.outcome_stage', $stage)
            ->whereBetween('todos.completed_at', [$from, $to]));
    }

    /**
     * Leads whose CURRENT stage was set inside the window:
     * COALESCE(stage_changed_at, created_at) between the two instants. A lead
     * that has never moved counts on the day it was created, in its first stage.
     *
     * The leads report's By stage rows and the Leads page's "Dates apply to:
     * Stage updated" both use this one scope, so a row and its drill-down cannot
     * disagree. Written as two branches rather than a COALESCE() so the
     * stage_changed_at side can still use the (stage, stage_changed_at) index.
     */
    public function scopeStageSetBetween($query, DateTimeInterface $from, DateTimeInterface $to)
    {
        $changed = $this->qualifyColumn('stage_changed_at');

        return $query->where(fn ($q) => $q
            ->whereBetween($changed, [$from, $to])
            ->orWhere(fn ($q) => $q->whereNull($changed)->whereBetween($this->qualifyColumn('created_at'), [$from, $to])));
    }

    /**
     * Neither a phone number nor an email: nobody can contact this person, so
     * an imported one is given no follow-up — the one exception to every open
     * lead having a pending to-do.
     */
    public function hasNoContactDetails(): bool
    {
        return $this->mobile_number === null && blank($this->email);
    }

    public function scopeOpen($query)
    {
        /*
         | Every terminal stage, including any that has been switched off. A
         | lead that booked before somebody retired the Booking done stage is
         | still booked, and reading only the active rows here would pull it
         | back into the open pipeline — where `Lead::open()->doesntHave(
         | 'pendingTodo')->count() === 0` would immediately stop holding.
         */
        return $query->whereNotIn('stage', CrmTaxonomy::terminalStages());
    }
}
