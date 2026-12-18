<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesDateRange;
use App\Http\Controllers\Concerns\ResolvesFilters;
use App\Http\Requests\LeadReassignRequest;
use App\Http\Requests\LeadRequest;
use App\Http\Requests\LeadSwitchProjectRequest;
use App\Models\ChannelPartner;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\Project;
use App\Models\User;
use App\Services\LeadActivityRecorder;
use App\Services\LeadAssignmentService;
use App\Services\LeadCreationService;
use App\Services\LeadFollowUpService;
use App\Services\LeadListQuery;
use App\Services\LeadTimeline;
use App\Services\LossEvents;
use App\Services\WhatsApp\BulkSender;
use App\Services\WhatsApp\WhatsAppSender;
use App\Support\CrmTaxonomy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class LeadController extends Controller
{
    use ResolvesDateRange, ResolvesFilters;

    /** The three fields that book a follow-up; they are not lead columns. */
    private const FOLLOW_UP_FIELDS = ['follow_up_type', 'follow_up_at', 'follow_up_remarks'];

    /** How long, in seconds, a create submission is remembered — see store(). */
    private const SUBMISSION_WINDOW = 60;

    public function __construct(
        private LeadFollowUpService $service,
        private LeadAssignmentService $assignment,
        private LeadActivityRecorder $activities,
        private LeadTimeline $timeline,
        private LeadCreationService $creation,
        private LeadListQuery $listQuery,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $filters = $this->filters($request);

        /*
         | One base query, built once and read twice.
         |
         | The stage chips have to answer "how would this list break down by
         | stage" — which is the list the user is looking at, every filter
         | applied, except the stage filter itself. Selecting "Lost" must not
         | make the other nine chips read zero.
         |
         | So the stage clause is the one thing this closure leaves out: the
         | page of rows adds it, the counts do not. A closure rather than a
         | clone, so the two cannot be the same query "by inspection" — they
         | are the same query because they come from the same expression.
         |
         | visibleTo() is inside it, which is what keeps a telecaller's chips
         | counting a telecaller's leads; the model's soft-delete scope comes
         | along for the same ride. The query itself is LeadListQuery, so the
         | bulk WhatsApp send acts on exactly this list.
         */
        $base = fn () => $this->listQuery->withoutStage($user, $filters);

        $leads = $this->listQuery->filtered($user, $filters)
            // eager load or a 25-row page fires 50 extra queries
            ->with([
                'project:id,name',
                // role too: the Assigned to column stacks it under the name
                'owner:id,first_name,last_name,role',
                'pendingTodo:id,lead_id,scheduled_at,type',
                /*
                 | The Source column's sub-line. `parent` comes with it because
                 | ChannelPartner appends display_label, which reads it — a
                 | broker under a firm has to arrive as "Ravi Kumar — Shreeji
                 | Realty" or two Ravis are one name on this page.
                 |
                 | A lead with no partner sends null and the column falls back
                 | to `broker_name`, which is where every pre-existing broker
                 | lead's answer still lives.
                 */
                'channelPartner:id,name,parent_id',
                'channelPartner.parent:id,name',
                // the "Repeat enquiry" label beside the stage
                'openEnquiries:id,lead_id,source,enquired_at',
            ])
            ->latest()
            // Carry this view’s filters so another tab cannot change pagination results.
            ->paginate(15)->appends(['reset' => 1] + $filters);

        return Inertia::render('Leads/Index', [
            'leads' => $leads,
            'stageCounts' => $this->stageCounts($base),
            // the "Repeat enquiry" chip after the stage chips: same filters, any stage
            'repeatCount' => $base()->whereHas('openEnquiries')->count(),
            'filters' => $this->withRangeWord($filters),
            'options' => $this->options($user),
            // the bulk WhatsApp send, admin only: the same tag list, in the
            // same order, as everywhere else a tag is picked
            'whatsappTags' => $user->isAdmin() ? $this->bulkTags() : [],
        ]);
    }

    /**
     * The stage breakdown of the list, as one grouped query.
     *
     * Zero-filled across every configured stage, so a stage nobody is sitting
     * in is a chip reading 0 rather than a chip that is not there — a missing
     * chip reads as a bug, and the row of them would reflow every time a filter
     * changed.
     *
     * The total is summed from the chips rather than counted again. It is the
     * "All" chip, and "All" disagreeing with the nine beside it is the one
     * failure this feature cannot survive.
     *
     * @param  callable(): Builder  $base
     * @return array{total: int, bars: list<array{key: string, label: string, value: int}>}
     */
    private function stageCounts(callable $base): array
    {
        $counts = $base()
            ->selectRaw('stage, count(*) as total')
            ->groupBy('stage')
            ->pluck('total', 'stage');

        // active stages in the admin's order, plus any retired one leads are
        // still standing in — the total under these chips is summed from them
        $bars = collect(CrmTaxonomy::stageUniverse($counts->keys()))
            ->map(fn ($label, $key) => [
                'key' => $key,
                'label' => $label,
                'value' => (int) ($counts[$key] ?? 0),
            ])->values()->all();

        return ['total' => array_sum(array_column($bars, 'value')), 'bars' => $bars];
    }

    /**
     * Every tag that can be switched on, by name, with why it cannot go in
     * bulk when it cannot — so the dropdown can say so rather than hide it.
     *
     * @return list<array{id: int, name: string, bulk_refusal: ?string, status: ?string, category: ?string, approval_warning: ?string, marketing: bool}>
     */
    private function bulkTags(): array
    {
        $bulk = app(BulkSender::class);
        $tags = MessageTemplate::active()->orderBy('name')->get();
        $facts = app(WhatsAppSender::class)->tagFacts($tags);

        return $tags
            ->map(fn (MessageTemplate $t) => ['id' => $t->id, 'name' => $t->name, 'bulk_refusal' => $bulk->refusal($t)] + $facts[$t->id])
            ->all();
    }

    /**
     * The filters this page owns. Leads have no default — an unfiltered list
     * is the starting point — so a missing key simply means "do not filter",
     * and that is what All time and the All chip are.
     */
    private function filters(Request $request): array
    {
        return $this->resolveFilters(
            $request,
            'leads',
            $this->listQuery->rules(),
            [],
            fn (array $state) => $this->listQuery->normalise($state),
        );
    }

    public function store(LeadRequest $request)
    {
        $user = $request->user();

        /*
         | Double-submit guard. The unique (mobile_number, project_id) index used
         | to be what stopped a triple-clicked Save from creating three leads;
         | the same number may now be added twice on purpose, so it cannot.
         | The first request through claims this key and the repeats are told
         | so and write nothing. Taken after validation, so a rejected form
         | never claims it, and given back if the create fails.
         */
        $submission = $this->submissionKey($request);

        if (! Cache::add($submission, true, self::SUBMISSION_WINDOW)) {
            return back()->with('warning', 'That lead was just submitted; the repeat was ignored.');
        }

        /*
         | Both writes or neither. onLeadCreated() gives the lead the first
         | to-do the user booked on the form, and "an open lead always has one"
         | is an invariant the whole To-do page leans on — a lead that committed
         | while its to-do failed would break it for good, and nothing in the
         | application would notice.
         */
        try {
            $lead = $this->creation->create(
                $this->leadAttributes($request), $user, $user,
                $this->followUpAt($request),
                $request->input('follow_up_type'),
                $request->input('follow_up_remarks'),
            );
        } catch (Throwable $e) {
            Cache::forget($submission);

            throw $e;
        }

        $response = back()->with('success', CrmTaxonomy::isTerminal($request->stage)
            ? 'Lead added.'
            : 'Lead added and follow-up scheduled.');

        $duplicate = $this->duplicateWarning($user, $lead->mobile_number, $lead->project_id === null ? null : (int) $lead->project_id, $lead->id);

        return $duplicate ? $response->with('warning', $this->duplicateWarningText($duplicate)) : $response;
    }

    public function show(Request $request, Lead $lead)
    {
        // LeadPolicy::view() — the same ownership rule visibleTo() applies to
        // the list, said for one row, and `see_all_leads` answers it for a
        // manager as well as an admin
        $this->authorize('view', $lead);

        return response()->json([
            'lead' => $lead->load([
                'project:id,name,location',
                'owner:id,first_name,last_name',
                // and its firm, which display_label reads
                'channelPartner:id,name,parent_id',
                'channelPartner.parent:id,name',
                'pendingTodo',
                'completedTodos.completer:id,first_name,last_name',
                'openEnquiries:id,lead_id,source,enquired_at',
            ])->append(['residence_type_labels', 'preferred_floor_labels']),
            // beside `lead`, never inside it: `lead` is exactly what it was
            // before the timeline existed, and every key the modal reads from
            // it is where it always was
            'timeline' => $this->timeline->for($lead),
            'reassignCandidates' => $this->reassignCandidates($request->user(), $lead),
            'sameMobile' => $this->sameMobile($request->user(), $lead),
        ]);
    }

    /**
     * Every other live lead with this lead's number, on any project — so two
     * people do not end up calling the same customer without knowing it.
     *
     * The name and owner of a lead this user cannot see are withheld, the
     * same rule checkDuplicate() follows; its project and stage are not.
     *
     * @return list<array{id: ?int, name: ?string, project: ?string, stage: string, owner: ?string}>
     */
    private function sameMobile(User $user, Lead $lead): array
    {
        if ($lead->mobile_number === null) {
            return [];
        }

        return Lead::query()
            ->where('mobile_number', $lead->mobile_number)
            ->where('id', '!=', $lead->id)
            ->with(['project:id,name', 'owner:id,first_name,last_name'])
            ->oldest('id')
            ->get()
            ->map(function (Lead $other) use ($user) {
                $canSee = $user->can('view', $other);

                return [
                    'id' => $canSee ? $other->id : null,
                    'name' => $canSee ? $other->full_name : null,
                    'project' => $other->project?->name,
                    'stage' => $other->stage,
                    'owner' => $canSee ? $other->owner?->display_name : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Who this lead could be manually reassigned to, by the role each stage
     * in the pipeline is worked by: active users of that role, minus the
     * current owner. Keyed by role rather than fixed to the lead's own
     * stage, because the reassign form lets a stage and a person be picked
     * together — moving a telecaller-stage lead onto a salesperson stage has
     * to offer salespeople without a second round trip to the server.
     *
     * The lead's own current role rides along too (via $lead->assigned_role),
     * so a terminal lead — whose stage answers no role at all — still offers
     * somebody to hand it to.
     *
     * A salesperson role is narrowed to the lead's own project for anybody
     * without `see_all_leads` — telecallers are a single company-wide desk
     * and are never narrowed, and admin is exempt from the project boundary
     * entirely, the same rule LeadReassignRequest checks on the way back in.
     *
     * @return array<string, list<array{id: int, name: string}>>
     */
    private function reassignCandidates(User $user, Lead $lead): array
    {
        return collect(CrmTaxonomy::stageRows())
            ->pluck('owner_role')
            ->push($lead->assigned_role)
            ->filter()
            ->unique()
            ->mapWithKeys(fn (string $role) => [
                $role => $this->reassignCandidatesForRole($role, $user, $lead),
            ])
            ->all();
    }

    /** @return list<array{id: int, name: string}> */
    private function reassignCandidatesForRole(string $role, User $user, Lead $lead): array
    {
        $query = $role === 'salesperson' && ! $user->can_('see_all_leads')
            ? $lead->project->salespeople()
            : User::query()->where('role', $role);

        return $query->active()
            ->where('users.id', '!=', $lead->assigned_to)
            ->orderBy('first_name')
            ->get()
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->display_name])
            ->values()
            ->all();
    }

    public function update(LeadRequest $request, Lead $lead)
    {
        // LeadRequest::authorize() already ran LeadPolicy::update() on this
        // same bound lead, so there is nothing left to check here

        $data = $this->leadAttributes($request);
        $stage = $data['stage'];
        unset($data['stage']);

        /*
         | The edit and its timeline rows commit together or not at all. This
         | transaction holds exactly what the bare update() used to write and
         | nothing more — the stage change below still commits on its own, as
         | it always has.
         |
         | The unit of a booking, or the reason for a loss, made on this same
         | save belongs to that stage change's entry rather than being a
         | separate edit: changeStage() records it from the saved lead.
         */
        DB::transaction(function () use ($lead, $data, $stage, $request) {
            $lead->update($data);

            $this->activities->edits(
                $lead,
                $request->user()->id,
                except: $lead->stage === $stage ? [] : match ($stage) {
                    'booking_done' => ['booked_unit'],
                    'lost' => ['reason'],
                    default => [],
                },
            );

            /*
             | A lead that stays lost and has its reason changed is a
             | correction of the loss it is sitting in, so that loss's own
             | record follows — otherwise the loss-reason report would keep
             | the reason the user just said was wrong.
             */
            if ($stage === 'lost' && $lead->stage === 'lost' && $lead->wasChanged('reason')) {
                $lead->todos()
                    ->where('outcome_stage', 'lost')
                    ->orderByDesc('completed_at')
                    ->orderByDesc('id')
                    ->limit(1)
                    ->update(['lost_reason' => $lead->reason]);
            }
        });

        // route every stage change through the service so history
        // and the next task stay consistent
        $notice = null;

        if ($lead->stage !== $stage) {
            $notice = $this->service->noticeFor(
                $this->service->changeStage(
                    $lead,
                    $stage,
                    [
                        'reason' => $request->input('reason'),
                        'booked_unit' => $request->input('booked_unit'),
                    ],
                    $this->followUpAt($request),
                    $request->input('follow_up_type'),
                    $request->input('follow_up_remarks'),
                )
            );
        }

        $response = back()->with('success', 'Lead updated.');

        // the service decided something on its own, or the number is already
        // on another lead — say so
        $duplicate = $this->duplicateWarning($request->user(), $lead->mobile_number, $lead->project_id === null ? null : (int) $lead->project_id, $lead->id);
        $warning = collect([$notice, $duplicate ? $this->duplicateWarningText($duplicate) : null])->filter()->implode(' ');

        return $warning !== '' ? $response->with('warning', $warning) : $response;
    }

    /**
     * Move a lead to a specific person by hand, optionally onto a different
     * stage in the same action. LeadReassignRequest has already checked the
     * role the target stage is worked by, the project boundary and that this
     * is actually a change; LeadFollowUpService::reassignTo() does the rest —
     * moves the pending to-do, writes the activity rows, and never touches
     * the round robin, because the person is the one this form asked for.
     */
    public function reassign(LeadReassignRequest $request, Lead $lead)
    {
        $to = User::findOrFail($request->validated('assigned_to'));

        $this->service->reassignTo($lead, $to, $request->validated('stage'));

        return back()->with('success', "Lead reassigned to {$to->display_name}.");
    }

    /**
     * Move a lead to a different project — the Follow-up page's "Switch
     * project" action. LeadSwitchProjectRequest has already checked the
     * target project is a real change and does not clash with an existing
     * lead there; LeadFollowUpService::switchProject() does the rest — moves
     * the lead itself, re-runs the stage-to-role assignment against the new
     * project, and moves the pending to-do if the owner changes.
     */
    public function switchProject(LeadSwitchProjectRequest $request, Lead $lead)
    {
        $to = Project::findOrFail($request->validated('project_id'));

        try {
            $outcome = $this->service->switchProject($lead, $to);
        } catch (UniqueConstraintViolationException $e) {
            // the narrow gap between LeadSwitchProjectRequest's check and the
            // save
            throw ValidationException::withMessages([
                'project_id' => 'This number already has a lead on that project.',
            ]);
        }

        $notice = "Lead switched to {$outcome['switched_to']}.";

        if ($outcome['reassigned_to']) {
            $notice .= " Reassigned to {$outcome['reassigned_to']}.";
        }

        return back()->with('success', $notice);
    }

    public function destroy(Lead $lead)
    {
        // was route middleware saying `role:admin`; it is a permission now, so
        // an admin who grants `delete_leads` to a manager gets what they asked
        // for rather than a toggle that does nothing
        $this->authorize('delete', $lead);

        $lead->todos()->where('status', 'pending')->update(['status' => 'cancelled']);
        $lead->delete();

        return back()->with('success', 'Lead deleted.');
    }

    /**
     * The lead's own columns, out of a payload that also carries the follow-up
     * this form books alongside it.
     *
     * The one thing normalised here is the partner link. A lead whose source is
     * not `broker` did not come through one, so it holds no
     * `channel_partner_id` — the modal clears the field when the source moves
     * off broker, and this is what makes that true of a stale tab as well.
     *
     * `broker_name` is deliberately absent from both ends of this. It is not in
     * validated() — see LeadRequest — so it is not written, not cleared and not
     * touched: the text on a lead from before channel partners existed survives
     * every edit made after them.
     *
     * @return array<string, mixed>
     */
    private function leadAttributes(LeadRequest $request): array
    {
        $data = Arr::except($request->validated(), self::FOLLOW_UP_FIELDS);

        if (($data['source'] ?? null) !== 'broker') {
            $data['channel_partner_id'] = null;
        }

        // optional when the lead already had none, and the column takes '' not NULL
        $data['last_name'] = (string) ($data['last_name'] ?? '');

        return $data;
    }

    /**
     * The follow-up datetime the user typed, as a Carbon in the app timezone,
     * or null when the form did not ask for one.
     *
     * Parsed and never adjusted. It is a moment a person chose, and there is
     * nothing left in the application that would move it.
     */
    private function followUpAt(Request $request): ?Carbon
    {
        return $request->filled('follow_up_at')
            ? Carbon::parse($request->input('follow_up_at'))
            : null;
    }

    /**
     * The cache key a create submission claims — see store(). The form sends
     * a fresh `submission_key` each time it opens, so a triple click shares
     * one key while a deliberate second lead with the same details does not.
     * A caller that sends none is keyed on its whole payload instead.
     */
    private function submissionKey(Request $request): string
    {
        $key = $request->input('submission_key');

        return 'lead-submission:'.$request->user()->id.':'.sha1(
            is_string($key) && $key !== '' ? $key : json_encode($request->except('submission_key'))
        );
    }

    /**
     * The advisory warning for a number already on another lead, or null. A
     * warning, never a refusal: the save it describes goes through.
     *
     * Picked by situation — one lead or several, same project or another,
     * open or closed — and always naming the existing customer, because the
     * name is what tells the user whether this is the same person. Except
     * where Lead::scopeVisibleTo() says this user cannot open that lead: then
     * neither the customer's name nor the owner's is given, only the project.
     *
     * With no project chosen yet, only leads on projects this user can see
     * are considered, and a lead on the same project is not a thing to name.
     * A deleted lead is mentioned only when it is all there is on this
     * project.
     *
     * @return array{headline: string, lines: list<string>, detail: string}|null
     */
    private function duplicateWarning(User $user, ?string $mobileNumber, ?int $projectId, ?int $exceptId = null): ?array
    {
        if ($mobileNumber === null) {
            return null;
        }

        $matches = Lead::withTrashed()
            ->where('mobile_number', $mobileNumber)
            ->when($exceptId, fn ($q, $id) => $q->where('id', '!=', $id))
            ->when($projectId === null, fn ($q) => $q->whereIn('project_id', $this->projectsVisibleTo($user)->select('projects.id')))
            ->with(['project:id,name', 'owner:id,first_name,last_name'])
            ->latest()
            ->orderByDesc('id')
            ->get();

        [$deleted, $live] = $matches->partition(fn (Lead $lead) => $lead->trashed());

        if ($live->isEmpty()) {
            $gone = $projectId === null ? null : $deleted->first(fn (Lead $lead) => (int) $lead->project_id === $projectId);

            return $gone ? [
                'headline' => "Was in the system — a deleted lead on {$this->projectName($gone)}",
                'lines' => [],
                'detail' => 'You can still save. An admin can restore the old lead instead.',
            ] : null;
        }

        $visibleIds = Lead::visibleTo($user)->whereKey($live->modelKeys())->pluck('id')->flip();
        $canOpen = fn (Lead $lead) => $visibleIds->has($lead->id);

        if ($live->count() > 1) {
            $lines = $live->take(3)->map(fn (Lead $lead) => implode(' · ', [
                $this->projectName($lead),
                CrmTaxonomy::stageLabel($lead->stage),
                $canOpen($lead) ? ($lead->owner?->display_name ?? 'unassigned') : 'another team member',
            ]))->values()->all();

            if ($live->count() > 3) {
                $lines[] = 'and '.($live->count() - 3).' more';
            }

            return [
                'headline' => "Already in the system — {$live->count()} leads with this number",
                'lines' => $lines,
                'detail' => 'You can still save.',
            ];
        }

        $lead = $live->first();

        if (! $canOpen($lead)) {
            return [
                'headline' => "Already in the system — on {$this->projectName($lead)}, handled by another team member.",
                'lines' => [],
                'detail' => 'You can still save. Check with the admin before calling.',
            ];
        }

        if (CrmTaxonomy::isTerminal($lead->stage)) {
            $stage = CrmTaxonomy::stageLabel($lead->stage);
            $reason = $lead->reason ? config("crm.lost_reasons.{$lead->reason}") : null;

            return [
                'headline' => implode(' · ', [
                    "Was in the system — {$lead->full_name}",
                    $this->projectName($lead),
                    $reason ? "{$stage} (".mb_strtolower($reason).')' : $stage,
                    $lead->created_at->timezone('Asia/Kolkata')->diffForHumans(),
                ]),
                'lines' => [],
                'detail' => "Saving creates a fresh enquiry. That's fine if they're back.",
            ];
        }

        $owner = $lead->owner?->display_name ?? 'nobody';
        $isMine = $lead->assigned_to === $user->id;

        if ($projectId !== null && (int) $lead->project_id !== $projectId) {
            return [
                'headline' => "This number is also on {$this->projectName($lead)} — ".implode(' · ', [
                    $lead->full_name,
                    CrmTaxonomy::stageLabel($lead->stage),
                    $isMine ? 'with you' : "with {$owner}",
                ]),
                'lines' => [],
                'detail' => 'Same person enquiring about another project is normal. Save as usual.',
            ];
        }

        return [
            'headline' => 'Already in the system — '.implode(' · ', [
                $lead->full_name,
                $this->projectName($lead),
                CrmTaxonomy::stageLabel($lead->stage),
                $isMine ? 'with you' : "with {$owner}",
            ]),
            'lines' => [],
            'detail' => match (true) {
                $isMine => 'You can still save. The existing lead is already yours.',
                $lead->owner !== null => "You can still save. If this is the same person, talk to {$lead->owner->first_name} first.",
                default => 'You can still save.',
            },
        ];
    }

    private function projectName(Lead $lead): string
    {
        return $lead->project?->name ?? 'no project';
    }

    /**
     * A duplicateWarning() as one line of text, for the toast flashed after
     * a save — the form it was shown on has closed by then.
     *
     * @param  array{headline: string, lines: list<string>, detail: string}  $warning
     */
    private function duplicateWarningText(array $warning): string
    {
        $headline = rtrim($warning['headline'], '.');

        return ($warning['lines'] === []
            ? "{$headline}."
            : "{$headline}: ".implode('; ', $warning['lines']).'.')
            .' '.$warning['detail'];
    }

    /**
     * Live duplicate check as the user types. Advisory only — the form shows
     * the warning and still lets the lead be saved. `project_id` is optional:
     * see duplicateWarning() for what is said without one.
     */
    public function checkDuplicate(Request $request)
    {
        $request->validate([
            'mobile_number' => ['required', 'digits:10'],
            'project_id' => ['nullable', 'exists:projects,id'],
        ]);

        $warning = $this->duplicateWarning(
            $request->user(),
            $request->mobile_number,
            $request->filled('project_id') ? $request->integer('project_id') : null,
            $request->integer('lead_id') ?: null,
        );

        return response()->json($warning
            ? ['exists' => true, ...$warning, 'message' => $this->duplicateWarningText($warning)]
            : ['exists' => false]);
    }

    /**
     * The active projects a NEW or edited lead may be filed against.
     *
     * The same project boundary Lead::scopeVisibleTo() and
     * LeadPolicy::onOwnProject() already apply: `see_all_leads` sees
     * everything, same as admin, and a salesperson without it is narrowed to
     * the project(s) they are tied to via `project_user` — the same
     * relationship the Reassign candidate list and the visibility scope both
     * read. Telecallers carry no such tie, so they are never narrowed either;
     * in practice they never reach this list at all, since `add_leads` is off
     * for them by default.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    private function visibleProjects(User $user)
    {
        return $this->projectsVisibleTo($user)->active()
            ->orderBy('projects.name')
            ->get(['projects.id', 'projects.name'])
            ->map(fn (Project $p) => ['id' => $p->id, 'name' => $p->name])
            ->values();
    }

    /**
     * Every project, active or not, inside the boundary visibleProjects()
     * describes — the scope the duplicate check searches when no project has
     * been chosen yet.
     */
    private function projectsVisibleTo(User $user): Builder|BelongsToMany
    {
        return $user->isSalesperson() && ! $user->can_('see_all_leads')
            ? $user->projects()
            : Project::query();
    }

    private function options($user): array
    {
        // the projects the add/edit-lead dropdown offers — see visibleProjects()
        $projects = $this->visibleProjects($user);

        return [
            /*
              | Every stage for the LABELS, the active keys for the CONTROLS.
              | StageBadge and the lead view read the first; the stage dropdown
              | on the form filters by the second, keeping whichever stage the
              | lead is already in even when that one has been switched off.
              */
            'stages' => CrmTaxonomy::allStages(),
            'activeStages' => CrmTaxonomy::activeStageKeys(),
            // which desk each stage belongs to — the reassign form reads this
            // to work out who to offer as the lead's stage changes under the
            // person picker, without asking the server again
            'stageOwnerRoles' => CrmTaxonomy::stageOwnerRoles(),
            /*
             | Who a NEW lead would be assigned to, stage by stage, for the
             | follow-up clash warning on the add-lead form and for nothing
             | else. By stage because the owner depends on the stage picked.
             |
             | Per project as well, because a salesperson is chosen from the
             | project's own team: project id => stage => user id, over EVERY
             | active project rather than only the ones the dropdown below
             | offers this user — a salesperson may hold a lead on a project
             | they are not tied to (see LeadAssignmentService::ownerFor()'s
             | "holder already doing the job" fallback), so the preview has to
             | cover it too, even though the dropdown itself does not.
             |
             | Read-only and advisory. It is LeadAssignmentService's answer
             | without taking a turn from the round robin; store() asks the
             | same service again and takes no owner from the request, so a
             | tampered value changes a sentence on screen and cannot change a
             | single row. An existing lead is not covered by this — the form
             | reads that one's own assigned_to.
             */
            'defaultOwners' => $this->assignment->preview($user, Project::active()->pluck('id')),
            'stageColors' => CrmTaxonomy::stageColors(),
            // today in IST. The date inputs use this as their max rather than
            // the browser clock, which may be in another timezone entirely.
            'today' => today()->toDateString(),
            'sources' => CrmTaxonomy::allSources(),
            'activeSources' => CrmTaxonomy::activeSourceKeys(),
            'reasons' => config('crm.lost_reasons'),
            'residenceTypes' => config('crm.residence_types'),
            'floors' => config('crm.floors'),
            // the Lost filter's reason dropdown: every reason, then the gap
            'lossReasons' => app(LossEvents::class)->reasonOptions(),
            'projects' => $projects,
            // LeadViewModal shows "Project not chosen" for leads on it
            'whatsAppDefaultProjectId' => Integration::whatsAppDefaultProjectId(),
            /*
             | The picker that replaced the free-text broker field.
             |
             | Active partners only, firms and brokers alike — a lead can come
             | through the firm itself, through a broker inside it, or through
             | an individual broker with no firm at all, and all three are rows
             | here. `parent` is eager loaded so a broker arrives labelled
             | "Ravi Kumar — Shreeji Realty" rather than as one of two Ravis.
             |
             | Firms first, then brokers, each alphabetically — the same order
             | the Channel Partners page uses.
             |
             | Everyone who can reach the lead form gets this list, not only
             | admins: a telecaller filing a broker lead has to be able to name
             | the broker. That is a narrower thing than the roster on
             | /channel-partners, which carries phone numbers, addresses and
             | contact people and stays behind `role:admin`.
             */
            'channelPartners' => ChannelPartner::active()
                ->with('parent:id,name')
                ->orderByRaw("CASE type WHEN 'firm' THEN 0 ELSE 1 END")
                ->orderBy('name')
                ->get(['id', 'name', 'type', 'parent_id'])
                ->map(fn (ChannelPartner $p) => [
                    'id' => $p->id,
                    // the raw name as well as the joined label: the near-match
                    // warning compares names, and similarity-keying
                    // "Ravi Kumar — Shreeji Realty" would fold the firm into
                    // the broker's own name and never match a bare "Ravi Kumar"
                    'name' => $p->name,
                    'label' => $p->display_label,
                    'type' => $p->type,
                ]),

            /*
             | What the inline "add a partner" form on this modal needs, and
             | nothing more: the two type labels, and the active firms a new
             | broker may be filed under.
             |
             | Shipped to everyone who can reach the lead form rather than to
             | admins only, for the same reason the partner list itself is: a
             | salesperson logging a broker lead has to be able to say which
             | firm that broker works for. These are names, not the roster —
             | the phone numbers, addresses and contact people stay behind
             | `role:admin` on the Channel Partners page.
             */
            'partnerTypes' => config('crm.channel_partner_types'),
            'partnerFirms' => ChannelPartner::firms()->active()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (ChannelPartner $f) => ['id' => $f->id, 'name' => $f->name]),
            'roleLabels' => config('crm.role_labels'),
            // the follow-up the form now books itself: what kind of task it is,
            // and which stages end the chain instead of continuing it
            'types' => config('crm.todo_types'),
            'terminalStages' => CrmTaxonomy::terminalStages(),
            'handoverStage' => CrmTaxonomy::handoverStage(),
            // the desk that stage hands leads to: a lead held by anyone else
            // changes hands when it gets there
            'handoverRole' => CrmTaxonomy::ownerRoleFor(CrmTaxonomy::handoverStage()),
            // the Assigned-to filter only means anything to someone who can
            // see past their own rows
            'users' => $user->can_('see_all_leads')
                ? User::whereIn('role', ['telecaller', 'salesperson'])
                // switched-off staff stay, their leads are still here; a
                // sign-up nobody approved never held one
                    ->approved()
                    ->get(['id', 'first_name', 'last_name'])
                : [],
            /*
             | What this user may do, resolved server-side. The page shows or
             | hides Add / Edit / Delete from these rather than from the role,
             | so a telecaller granted `add_leads` gets the button — and the
             | policy is still what actually decides on the way back in.
             */
            'can' => [
                'add' => $user->can_('add_leads'),
                'edit' => $user->can_('edit_leads'),
                'delete' => $user->can_('delete_leads'),
            ],
        ];
    }
}
