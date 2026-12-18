<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadEnquiry;
use App\Models\Todo;
use App\Support\CrmTaxonomy;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * The only writer of `lead_activities`.
 *
 * LeadFollowUpService and LeadController both call this, and neither opens a
 * transaction for it: every method here is called from inside the transaction
 * of the change being described, so the row commits with that change or rolls
 * back with it. Nothing here may be called after a commit.
 *
 * The actor is always passed in, never read from the session. The follow-up
 * service knows when automation is acting (asSystem()) and passes null then;
 * reading Auth here would hand the rule's run to whoever happened to be
 * signed in.
 *
 * ORDER MATTERS. A head row is written before anything else the action does,
 * and its children after it. LeadTimeline groups children under the head
 * before them by id, and decides which old to-dos predate this table by the
 * first row's timestamp — a head written after the to-do it describes could
 * let that to-do show a second time.
 */
class LeadActivityRecorder
{
    /** Columns a lead-form save touches that are bookkeeping, not an edit. */
    private const NOT_EDITS = ['created_at', 'updated_at', 'stage_changed_at', 'last_activity_at'];

    /**
     * A lead was created: the stage it arrived at, and what it arrived with.
     *
     * The creator is the lead's own `created_by` — null for an imported lead,
     * which nobody typed in.
     */
    public function created(Lead $lead): void
    {
        $this->write($lead, $lead->created_by, LeadActivity::Created, to: $lead->stage);

        foreach (['source', 'project_id', 'channel_partner_id', 'assigned_to', 'booked_unit', 'reason'] as $field) {
            if (filled($lead->{$field})) {
                $this->write($lead, $lead->created_by, LeadActivity::Detail, $field, to: $lead->{$field});
            }
        }
    }

    /**
     * Whatever the lead's last save() changed, one row per field.
     *
     * Reads the model's own change set, so it must be called straight after
     * the save and before anything else saves the same instance.
     *
     * @param  list<string>  $except  fields that belong to another action's
     *                                entry — the unit of a booking made on the
     *                                same form, say
     */
    public function edits(Lead $lead, ?int $userId, array $except = []): void
    {
        $previous = $lead->getPrevious();

        foreach (Arr::except($lead->getChanges(), [...self::NOT_EDITS, ...$except]) as $field => $value) {
            $this->write($lead, $userId, LeadActivity::FieldUpdated, $field, $previous[$field] ?? null, $value);
        }
    }

    /**
     * The stage is about to move without a call being logged. Called before
     * the move is written, so the lead still holds the stage it is leaving.
     */
    public function stageChanging(Lead $lead, ?int $userId, string $to, string $remark): void
    {
        $this->write($lead, $userId, LeadActivity::StageChanged, 'stage', $lead->stage, $to, $remark);
    }

    /**
     * A follow-up is about to be completed. Called before the to-do is closed
     * and before the stage moves, so the lead still holds the stage it is
     * leaving. `field` is the follow-up's type: a call, a site visit.
     */
    public function followUpCompleting(Lead $lead, Todo $todo, ?int $userId, string $to, string $remark): void
    {
        $this->write($lead, $userId, LeadActivity::FollowUpCompleted, $todo->type, $lead->stage, $to, $remark);
    }

    /**
     * What a booking was for, or why a lead was lost. Called after the stage
     * has been applied, so these are the values that were actually saved.
     */
    public function outcome(Lead $lead, ?int $userId): void
    {
        $field = match ($lead->stage) {
            'booking_done' => 'booked_unit',
            'lost' => 'reason',
            default => null,
        };

        if ($field && filled($lead->{$field})) {
            $this->write($lead, $userId, LeadActivity::Detail, $field, to: $lead->{$field});
        }
    }

    /**
     * A follow-up was booked.
     *
     * @param  bool  $onItsOwn  true when booking it was the whole action; false
     *                          when it is the next task of a call, a stage
     *                          change or a new lead
     */
    public function followUp(Todo $todo, ?int $userId, bool $onItsOwn): void
    {
        $this->write(
            $todo->lead_id,
            $userId,
            $onItsOwn ? LeadActivity::FollowUpScheduled : LeadActivity::NextFollowUp,
            $todo->type,
            to: $todo->scheduled_at->toDateTimeString(),
            remark: $todo->remarks,
        );
    }

    /**
     * The lead changed hands.
     *
     * @param  bool  $handover  true when reaching the handover stage moved it,
     *                          which makes this part of that stage change
     */
    public function reassigned(Lead $lead, ?int $userId, ?int $from, int $to, bool $handover): void
    {
        $this->write(
            $lead,
            $userId,
            $handover ? LeadActivity::HandedOver : LeadActivity::Reassigned,
            'assigned_to',
            $from,
            $to,
            $handover
                ? 'Handed over on reaching '.CrmTaxonomy::stageLabel($lead->stage).'.'
                : null,
        );
    }

    /**
     * A lead moved to a different project by hand — the Follow-up page's
     * "Switch project" action. Called before `project_id` is written, so the
     * lead still holds the project it is leaving, the same ordering
     * `stageChanging()` uses for a stage.
     *
     * Written before assign() runs, so a reassignment this causes writes its
     * `handed_over` row straight after this one and nests under it exactly as
     * a stage-crossing handover nests under its stage change — see
     * LeadFollowUpService::switchProject().
     */
    public function projectSwitched(Lead $lead, ?int $userId, int $from, int $to): void
    {
        $this->write($lead, $userId, LeadActivity::ProjectSwitched, 'project_id', $from, $to);
    }

    /**
     * A pending follow-up's date/time was changed after it was booked — the
     * Follow-ups page's reschedule form. Called before the to-do itself is
     * updated, so `$from` is read off the row rather than off this call's
     * argument order alone.
     *
     * Its own head row, never folded into whichever entry originally booked
     * the follow-up: that entry keeps the date it was written with, and the
     * person editing it now may not be the person who booked it.
     */
    public function followUpRescheduled(Todo $todo, ?int $userId, Carbon $from, Carbon $to): void
    {
        $this->write(
            $todo->lead_id,
            $userId,
            LeadActivity::FollowUpRescheduled,
            $todo->type,
            $from->toDateTimeString(),
            $to->toDateTimeString(),
        );
    }

    /**
     * A pending follow-up was called off before it happened.
     */
    public function followUpCancelled(Todo $todo, ?int $userId): void
    {
        $this->write(
            $todo->lead_id,
            $userId,
            LeadActivity::FollowUpCancelled,
            $todo->type,
            $todo->scheduled_at->toDateTimeString(),
        );
    }

    /**
     * The WhatsApp opt-out switched on or off. Its own row because the lead's
     * columns are cleared when it is switched off — this is where "who let
     * WhatsApp messages through again, and when" survives.
     */
    public function whatsAppOptOut(Lead $lead, ?int $userId, bool $optedOut): void
    {
        $this->write(
            $lead,
            $userId,
            LeadActivity::FieldUpdated,
            'whatsapp_opt_out',
            $optedOut ? 'allowed' : 'opted_out',
            $optedOut ? 'opted_out' : 'allowed',
        );
    }

    /**
     * The customer enquired again from an integration — see
     * IncomingLeadService. Written before anything the enquiry causes, so a
     * reopen's stage change follows it on the timeline.
     *
     * Points at the `lead_enquiries` row rather than copying it: the source,
     * project and form the timeline prints are read from there.
     *
     * `$at` dates the row: `enquiries:backfill` records an enquiry that
     * arrived before this was written, at the time it arrived.
     */
    public function enquiredAgain(Lead $lead, ?int $userId, LeadEnquiry $enquiry, ?Carbon $at = null): void
    {
        $this->write($lead, $userId, LeadActivity::EnquiredAgain, 'lead_enquiry_id', to: $enquiry->id, at: $at);
    }

    private function write(
        Lead|int $lead,
        ?int $userId,
        string $action,
        ?string $field = null,
        mixed $from = null,
        mixed $to = null,
        ?string $remark = null,
        ?Carbon $at = null,
    ): void {
        LeadActivity::create(array_filter(['created_at' => $at]) + [
            'lead_id' => $lead instanceof Lead ? $lead->id : $lead,
            'user_id' => $userId,
            'action' => $action,
            'field' => $field,
            'from_value' => $from === null ? null : (string) $from,
            'to_value' => $to === null ? null : (string) $to,
            'remark' => $remark,
        ]);
    }
}
