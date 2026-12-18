<?php

namespace App\Services;

use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadEnquiry;
use App\Models\User;
use App\Support\CrmTaxonomy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A lead arriving from a machine rather than from a person at a keyboard.
 *
 * Everything provider-specific has already happened by the time this is called
 * — the Graph fetch, the field-name guessing, the phone stripping — so what is
 * left is the part that must be identical to the Leads page: create the row,
 * then hand it to LeadFollowUpService for its first follow-up, both inside one
 * transaction. That is exactly the shape of LeadController::store(), and it is
 * the reason an imported lead cannot break the invariant the To-do page rests
 * on.
 *
 * The two outcomes that are not "created" live here too, because both are
 * decisions about whether a lead should exist and neither is Meta's business:
 * a redelivered external_id, and a phone number already enquiring about this
 * project.
 */
class IncomingLeadService
{
    public function __construct(
        private LeadFollowUpService $followUps,
        private LeadAssignmentService $assignment,
        private AlertService $alerts,
        private LeadActivityRecorder $activities,
    ) {}

    /** Where every imported lead starts: nobody has spoken to them yet. */
    private const STAGE = 'fresh';

    /** @var string returned by import() when the same external_id arrived before */
    public const DUPLICATE = 'duplicate';

    /** @var string returned when this number is already enquiring about this project */
    public const REPEAT = 'repeat_enquiry';

    /**
     * Create the lead and its first follow-up, or say why not.
     *
     * The project and holder default to the integration's own settings; a
     * caller that has routed the lead by its form — LeadFormRouter — passes
     * the form's instead.
     *
     * A lead with no phone number is still created — the client paid for the
     * click, and a discarded enquiry is a customer nobody ever hears about. It
     * skips the repeat check, gets an Email follow-up instead of a Call, and
     * its owner is alerted. With no email either there is nothing anybody can
     * do, so it gets no follow-up at all; it exists so the volume of such
     * leads per source and form can be seen.
     *
     * `$repeatOnAnyProject` widens the repeat check from this project to every
     * project: a number with a live lead anywhere is a repeat enquiry on the
     * most recently active one. The 11za job asks for it while tag routing is
     * off, when every lead lands on one holding project and the customer may
     * already have been moved to their real one.
     *
     * A repeat enquiry on a lead that is not deleted is recorded — a
     * `lead_enquiries` row and a line on the lead's history — and its owner
     * is alerted; a lost lead is reopened as a fresh one first. See
     * enquiredAgain(). `$formLabel` is the form or campaign it came through,
     * kept on that row.
     *
     * @param  array{first_name: string, last_name: string, mobile_number: ?string, email: ?string}  $attributes
     * @return array{result: string, lead: ?Lead, message: string, reopened?: bool, enquiry_id?: int}
     */
    public function import(
        Integration $integration,
        string $externalId,
        array $attributes,
        string $source,
        ?int $projectId = null,
        ?int $holderId = null,
        ?string $formId = null,
        bool $repeatOnAnyProject = false,
        ?string $formLabel = null,
    ): array {
        $projectId ??= (int) $integration->setting('default_project_id');
        $holder = User::find($holderId ?? $integration->setting('assign_to_user_id'));

        if (! $holder) {
            // configured against somebody who has since been deleted: a lead
            // with no owner would be invisible on every list in the application
            throw new \RuntimeException('The user this integration assigns leads to no longer exists.');
        }

        /*
         | The same person, enquiring again.
         |
         | Not an error: they have filled in a second form, perhaps from a
         | different ad. But they already have a lead on this project with an
         | owner and a pending follow-up, and a second row would split one
         | conversation in two and put the same customer on two people's call
         | lists.
         |
         | The form may add the same number twice on purpose; this path may
         | not. Nothing in the schema enforces it any more, so the check and
         | the insert run under one lock per number and project — two
         | different enquiries from the same person arriving at once are still
         | one lead and one repeat, as they were when the index refused the
         | second. The external_id check runs inside it as well, so a
         | redelivery that waited on the lock is still called a duplicate.
         */
        // with no number there is no repeat to race on, only a redelivery
        $lockKey = $attributes['mobile_number'] ?? "external:{$externalId}";

        $outcome = Cache::lock("incoming-lead:{$projectId}:{$lockKey}", 30)
            ->block(10, function () use ($externalId, $attributes, $formId, $projectId, $holder, $source, $repeatOnAnyProject, $formLabel) {
                $outcome = $this->importOnce($externalId, $attributes + ['source_form_id' => $formId], $projectId, $holder, $source, $repeatOnAnyProject);

                // under the same lock, so two enquiries at once reopen a lost lead once
                if ($outcome['result'] === self::REPEAT && ! $outcome['lead']->trashed()) {
                    $enquiry = $this->enquiredAgain($outcome['lead'], $source, $projectId, $holder, $formLabel);
                    // the caller links it to the activity-log row it writes next
                    $outcome['enquiry_id'] = $enquiry->id;
                    $outcome['reopened'] = $enquiry->reopened;

                    if ($outcome['reopened']) {
                        $outcome['message'] .= ' It was lost, so it was reopened as fresh.';
                    }
                }

                return $outcome;
            });

        if ($outcome['result'] === self::REPEAT) {
            $this->alertRepeat($outcome['lead'], $source, $outcome['reopened'] ?? false);
        }

        if ($outcome['result'] === 'created' && $outcome['lead']->mobile_number === null && filled($outcome['lead']->email)) {
            $this->alertNoPhone($outcome['lead'], $source);
        }

        return $outcome;
    }

    /**
     * The repeat check and the insert, run while import() holds the lock.
     *
     * @param  array{first_name: string, last_name: string, mobile_number: ?string, email: ?string, source_form_id: ?string}  $attributes
     * @return array{result: string, lead: ?Lead, message: string}
     */
    private function importOnce(string $externalId, array $attributes, int $projectId, User $holder, string $source, bool $repeatOnAnyProject = false): array
    {
        /*
         | Idempotency, first pass.
         |
         | withTrashed(), because `leads.external_id` is unique across deleted
         | rows too — a lead that was imported and then deleted must not come
         | back on Meta's next retry, and an insert that ignored the trashed row
         | would fail on the index rather than skip.
         */
        $existing = Lead::withTrashed()->where('external_id', $externalId)->first();

        if ($existing) {
            return [
                'result' => self::DUPLICATE,
                'lead' => $existing,
                'message' => "Already imported as lead #{$existing->id}; nothing created.",
            ];
        }

        $returning = $repeatOnAnyProject && $attributes['mobile_number'] !== null
            ? Lead::where('mobile_number', $attributes['mobile_number'])
                ->with('project:id,name')
                ->orderByDesc('last_activity_at')
                ->orderByDesc('id')
                ->first()
            : null;

        if ($returning) {
            return [
                'result' => self::REPEAT,
                'lead' => $returning,
                'message' => "Already a lead on {$returning->project?->name} (lead #{$returning->id}) — a repeat enquiry, not a new lead.",
            ];
        }

        // where('mobile_number', null) is IS NULL, which would match every
        // other phoneless lead on the project — no number is no repeat
        $repeat = $attributes['mobile_number'] === null ? null : Lead::withTrashed()
            ->where('mobile_number', $attributes['mobile_number'])
            ->where('project_id', $projectId)
            ->first();

        if ($repeat) {
            return [
                'result' => self::REPEAT,
                'lead' => $repeat,
                'message' => $repeat->trashed()
                    ? "This number is on deleted lead #{$repeat->id} for this project. Restore that lead rather than importing it again."
                    : "This number is already lead #{$repeat->id} on this project — a repeat enquiry, not a new lead.",
            ];
        }

        try {
            $lead = DB::transaction(function () use ($attributes, $externalId, $projectId, $holder, $source) {
                /*
                 | Routed like every other new lead: by its stage and project,
                 | through the same LeadAssignmentService the Leads page and the
                 | handover use. The integration's configured user is the
                 | holder — they keep it when they are on the stage's desk, and
                 | it falls back to them when that desk is empty — but a `fresh`
                 | lead goes to a telecaller whoever was configured, because
                 | calling it is the only work it has.
                 |
                 | Asked here, after the two early returns and inside the
                 | transaction, so neither a redelivery nor a concurrent one the
                 | external_id index refuses takes a turn from a round robin.
                 */
                $owner = $this->assignment->ownerFor(self::STAGE, $holder, $projectId);

                $lead = Lead::create($attributes + [
                    'project_id' => $projectId,
                    'source' => $source,
                    'external_id' => $externalId,
                    'stage' => self::STAGE,
                    'assigned_to' => $owner->id,
                    'assigned_role' => $owner->role,
                    // nobody typed this in; created_by is nullable and stays
                    // null, which is what marks a lead as machine-created
                    'created_by' => null,
                    'stage_changed_at' => now(),
                    'last_activity_at' => now(),
                ]);

                /*
                 | The follow-up, through the service that owns them.
                 |
                 | Scheduling is manual everywhere else in this application —
                 | the user types a date on the form — so an imported lead has
                 | nobody to type one and would land with no pending task at
                 | all. That is not a cosmetic gap: an open lead with no pending
                 | to-do appears on no tab of the To-do page, in no dashboard
                 | panel and on nobody's list, and would never be called.
                 |
                 | now() puts it in the assigned user's Due today, which is the
                 | correct urgency for a lead that has this second raised its
                 | hand on an advert.
                 */
                $from = 'Lead arrived from '.config("integrations.providers.$source.name", $source);

                match (true) {
                    $lead->mobile_number !== null => $this->followUps->onLeadCreated(
                        $lead, now(), 'call', "{$from}. Call as soon as possible.",
                    ),
                    filled($lead->email) => $this->followUps->onLeadCreated(
                        $lead, now(), 'email', "{$from} with no phone number. Email {$lead->email} today and ask for one.",
                    ),
                    // no way to reach them: recorded as created, nothing to schedule
                    default => $this->followUps->onLeadCreated($lead),
                };

                return $lead;
            });
        } catch (UniqueConstraintViolationException $e) {
            /*
             | Idempotency, second pass — and the one that actually holds.
             |
             | The checks above are a read followed by a write, so two
             | deliveries of the same leadgen_id arriving at once can both pass
             | them. The unique index is what makes the guarantee, and this is
             | where that refusal is turned back into "duplicate" rather than a
             | failed job Meta would retry forever.
             */
            return [
                'result' => self::DUPLICATE,
                'lead' => Lead::withTrashed()->where('external_id', $externalId)->first(),
                'message' => 'A concurrent delivery created this lead first; nothing created.',
            ];
        }

        return ['result' => 'created', 'lead' => $lead, 'message' => "Lead #{$lead->id} created."];
    }

    /**
     * Record a repeat enquiry on a lead that is not deleted, and reopen it if
     * it was lost.
     *
     * The history line and the `lead_enquiries` row are written together,
     * before anything the enquiry causes. A lost lead then goes back to
     * STAGE exactly as a new incoming lead would arrive: the owner
     * assignment->ownerFor() gives a new lead, and the same Call follow-up
     * due now — see LeadFollowUpService::reopen(). Any other stage, booked
     * included, is left as it is: stage, owner and follow-ups.
     *
     * @return LeadEnquiry the row written; `reopened` says whether the lead was
     */
    private function enquiredAgain(Lead $lead, string $source, int $projectId, User $holder, ?string $formLabel): LeadEnquiry
    {
        // the lead-source label, as the panel and the history print it
        $from = CrmTaxonomy::sourceLabel($source);

        $enquiry = DB::transaction(function () use ($lead, $source, $projectId, $formLabel) {
            // locked like every other writer of the lead's history
            Lead::whereKey($lead->id)->lockForUpdate()->first();

            $enquiry = LeadEnquiry::create([
                'lead_id' => $lead->id,
                'source' => $source,
                'project_id' => $projectId,
                'form_name' => filled($formLabel) ? mb_substr($formLabel, 0, 255) : null,
                'enquired_at' => now(),
            ]);

            $this->activities->enquiredAgain($lead, null, $enquiry);

            return $enquiry;
        });

        if ($lead->fresh()?->stage !== 'lost') {
            $this->followUpIfNone($lead->fresh(), $holder, $from);

            return $enquiry;
        }

        $this->reopenLost($lead, $enquiry, $holder);

        return $enquiry;
    }

    /**
     * Reopen a lost lead that enquired again, as `$enquiry`: back to STAGE,
     * owned by whoever assignment->ownerFor() gives a new lead, with a Call
     * due now — see LeadFollowUpService::reopen(). Marks the enquiry
     * reopened. The enquiry's own history line must already be written.
     *
     * Also what `enquiries:backfill --reopen-lost` runs; it then alerts the
     * new owner with alertRepeat() itself, as import() does.
     *
     * @return bool false when nobody could own it or it is no longer lost
     */
    public function reopenLost(Lead $lead, LeadEnquiry $enquiry, ?User $holder): bool
    {
        $from = CrmTaxonomy::sourceLabel($enquiry->source);
        $owner = $this->assignment->ownerFor(self::STAGE, $holder, $lead->project_id);

        if (! $owner) {
            return false;
        }

        $reopened = $this->followUps->asSystem(fn () => $this->followUps->reopen(
            $lead,
            $owner,
            self::STAGE,
            now(),
            'call',
            "Lost earlier, enquired again via {$from}. Call as soon as possible.",
            "Reopened: enquired again via {$from}",
        ));

        if ($reopened) {
            $enquiry->update(['reopened' => true]);
        }

        return $reopened;
    }

    /**
     * An open lead that enquired again with nothing booked gets what a new
     * incoming lead gets: a Call due now. Its owner keeps it; with nobody
     * active holding it, it goes where a new lead at its stage would — the
     * integration's holder or that stage's desk — and alertRepeat() tells
     * them.
     *
     * A lead that already has a pending follow-up keeps it, date and all.
     * A booked lead gets none: a closed lead has no next task anywhere in
     * this application, and scheduleFollowUp() refuses one — its dashboard
     * row offers Mark handled instead.
     */
    private function followUpIfNone(Lead $lead, User $holder, string $from): void
    {
        if ($lead->isTerminal() || $lead->todos()->where('status', 'pending')->exists()) {
            return;
        }

        $this->followUps->asSystem(function () use ($lead, $holder, $from) {
            if (! $lead->owner?->is_active) {
                $owner = $this->assignment->ownerFor($lead->stage, $holder, $lead->project_id);

                if ($owner) {
                    $this->followUps->assign($lead, $owner);
                }
            }

            $this->followUps->scheduleFollowUp($lead, now(), 'call', "Enquired again via {$from}");
        });
    }

    /**
     * A customer who already has a lead has enquired again: tell its owner,
     * or every admin when nobody active holds it.
     */
    public function alertRepeat(Lead $lead, string $source, bool $reopened): void
    {
        if ($lead->trashed()) {
            return;
        }

        // reopening may have given it a new owner
        $lead = $lead->fresh(['owner', 'project']);
        $from = CrmTaxonomy::sourceLabel($source);

        [$title, $body] = $reopened
            ? ["{$lead->full_name} enquired again — reopened as Fresh",
                "This customer was lost and has enquired again through {$from}. They are back as a fresh lead on {$lead->project?->name} with a call due now."]
            : ["{$lead->full_name} enquired again via {$from}",
                "This customer enquired again through {$from}. They are already a lead on {$lead->project?->name}."];

        $lead->owner?->is_active
            ? $this->alerts->raise(recipient: $lead->owner, type: 'lead_repeat_enquiry', title: $title, body: $body, lead: $lead)
            : $this->alerts->raiseMany($this->alerts->admins(), 'lead_repeat_enquiry', $title, $body, $lead);
    }

    /**
     * Tell the owner, and only the owner: these are rare, and an alert sent to
     * everyone is ignored by everyone. If nobody acts, the overdue and
     * stuck-lead alerts catch it like any other lead.
     */
    private function alertNoPhone(Lead $lead, string $source): void
    {
        if (! $lead->owner) {
            return;
        }

        $this->alerts->raise(
            recipient: $lead->owner,
            type: 'lead_missing_phone',
            title: "{$lead->full_name} — no phone number, email {$lead->email}",
            body: 'This lead arrived from '.config("integrations.providers.$source.name", $source)
                .' without a phone number. Email them today and ask for one.',
            lead: $lead,
            severity: 'warning',
            actionUrl: route('leads.index', ['search' => $lead->email]),
        );
    }
}
