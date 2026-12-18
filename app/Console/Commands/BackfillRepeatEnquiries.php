<?php

namespace App\Console\Commands;

use App\Models\Integration;
use App\Models\IntegrationEvent;
use App\Models\Lead;
use App\Models\LeadEnquiry;
use App\Models\LeadFormRoute;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use App\Services\IncomingLeadService;
use App\Services\LeadActivityRecorder;
use App\Support\CrmTaxonomy;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One-off: record the repeat enquiries the Integrations log holds from before
 * repeat enquiries were recorded, so the dashboard panel and the lead
 * timelines start with this month's rather than empty.
 *
 * Reads `integration_events` rows with result `repeat_enquiry` from --from
 * (default: the 1st of this month, IST) and writes, for each one whose lead
 * still exists, the `lead_enquiries` row and the "Enquired again" history
 * line the live import would have written, dated when the event arrived. An
 * enquiry the lead has since been followed up on — a to-do completed after
 * it — is recorded as handled at that moment; only unanswered ones stay open.
 *
 * Nothing is changed without --apply. No follow-ups, no alerts and no stage
 * changes, except with --reopen-lost: then a lead that is still lost and
 * whose repeat is still unanswered is reopened exactly as the live import
 * reopens one.
 *
 * Idempotent: a row carries its event's id, unique, and an event already
 * recorded — by this command, or live by an import — is skipped.
 */
class BackfillRepeatEnquiries extends Command
{
    protected $signature = 'enquiries:backfill
                            {--from= : first day to read events from, YYYY-MM-DD (default: the 1st of this month)}
                            {--reopen-lost : reopen still-lost leads whose repeat is still unanswered}
                            {--apply : write the changes; without it this only reports}';

    protected $description = 'Record repeat enquiries logged before they were recorded (dry run unless --apply)';

    /** A live enquiry row this close to an event is that event, recorded live before rows carried event ids. */
    private const LIVE_MATCH_SECONDS = 60;

    public function handle(IncomingLeadService $incoming, LeadActivityRecorder $activities): int
    {
        $from = $this->from();

        if (! $from) {
            $this->error('--from must be a date in the form YYYY-MM-DD.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $reopenLost = (bool) $this->option('reopen-lost');

        $this->info(($apply ? 'Applying' : 'Dry run — nothing will be changed').". Repeat enquiries logged from {$from->format('d M Y')}.");

        $events = IntegrationEvent::where('result', 'repeat_enquiry')
            ->where('created_at', '>=', $from)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        [$plans, $skipped] = $this->plan($events);

        if ($apply) {
            foreach ($plans as $plan) {
                $this->record($plan, $activities);
            }
        }

        $reopens = $this->reopenCandidates($plans);

        if ($apply && $reopenLost) {
            foreach ($reopens as $leadId => $plan) {
                $lead = Lead::findOrFail($leadId);
                $enquiry = LeadEnquiry::where('integration_event_id', $plan['event']->id)->firstOrFail();
                $holder = User::find(Integration::forProvider($plan['event']->provider)->setting('assign_to_user_id'));

                if ($incoming->reopenLost($lead, $enquiry, $holder)) {
                    $incoming->alertRepeat($lead, $enquiry->source, true);
                } else {
                    $reopens->forget($leadId);
                    $this->warn("Lead #{$leadId} was not reopened: no one to assign it to, or it is no longer lost.");
                }
            }
        }

        $this->report($events, $plans, $skipped, $reopens, $apply, $reopenLost);

        return self::SUCCESS;
    }

    private function from(): ?Carbon
    {
        $raw = $this->option('from');

        if ($raw === null) {
            return Carbon::now('Asia/Kolkata')->startOfMonth();
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $raw, 'Asia/Kolkata');
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->format('Y-m-d') === $raw ? $date : null;
    }

    /**
     * Which events become a row, and why the rest do not.
     *
     * @return array{0: list<array{event: IntegrationEvent, lead: Lead, source: string, project_id: ?int, handled: ?Todo}>, 1: array<string, list<IntegrationEvent>>}
     */
    private function plan($events): array
    {
        $recorded = LeadEnquiry::whereIn('integration_event_id', $events->pluck('id'))->pluck('integration_event_id')->flip();
        $plans = [];
        $skipped = [];

        foreach ($events as $event) {
            if ($recorded->has($event->id)) {
                $skipped['already recorded'][] = $event;

                continue;
            }

            $leadId = $event->lead_id ?? $this->leadIdFromMessage($event->message);

            if (! $leadId) {
                $skipped['no lead in the event'][] = $event;

                continue;
            }

            $lead = Lead::withTrashed()->find($leadId);

            if (! $lead) {
                $skipped['lead does not exist'][] = $event;

                continue;
            }

            if ($lead->trashed()) {
                $skipped['lead deleted'][] = $event;

                continue;
            }

            $recordedLive = LeadEnquiry::where('lead_id', $lead->id)
                ->whereNull('integration_event_id')
                ->whereBetween('enquired_at', [
                    $event->created_at->copy()->subSeconds(self::LIVE_MATCH_SECONDS),
                    $event->created_at->copy()->addSeconds(self::LIVE_MATCH_SECONDS),
                ])
                ->exists();

            if ($recordedLive) {
                $skipped['already recorded'][] = $event;

                continue;
            }

            $plans[] = [
                'event' => $event,
                'lead' => $lead,
                // the provider is the source, exactly as the import jobs pass it
                'source' => $event->provider,
                'project_id' => $this->projectFor($event),
                // the first follow-up completed or outcome logged after it
                'handled' => Todo::where('lead_id', $lead->id)
                    ->where('status', 'completed')
                    ->where('completed_at', '>', $event->created_at)
                    ->orderBy('completed_at')
                    ->orderBy('id')
                    ->first(),
            ];
        }

        return [$plans, $skipped];
    }

    /** "… lead #123 …", as the import's messages name the lead. */
    private function leadIdFromMessage(?string $message): ?int
    {
        return preg_match('/lead #(\d+)/i', (string) $message, $m) ? (int) $m[1] : null;
    }

    /**
     * The project the enquiry came for, as the router would have picked it:
     * the event's form or tag when it is mapped to an active project,
     * otherwise the integration's default project.
     */
    private function projectFor(IntegrationEvent $event): ?int
    {
        $routed = filled($event->form_id)
            ? LeadFormRoute::forProvider($event->provider)->where('form_id', $event->form_id)->value('project_id')
            : null;

        if ($routed && Project::active()->whereKey($routed)->exists()) {
            return $routed;
        }

        $default = (int) Integration::forProvider($event->provider)->setting('default_project_id');

        return $default && Project::whereKey($default)->exists() ? $default : null;
    }

    /**
     * The row and its history line, dated when the event arrived.
     *
     * @param  array{event: IntegrationEvent, lead: Lead, source: string, project_id: ?int, handled: ?Todo}  $plan
     */
    private function record(array $plan, LeadActivityRecorder $activities): LeadEnquiry
    {
        return DB::transaction(function () use ($plan, $activities) {
            // locked like every other writer of the lead's history
            Lead::whereKey($plan['lead']->id)->lockForUpdate()->first();

            $enquiry = LeadEnquiry::create([
                'lead_id' => $plan['lead']->id,
                'integration_event_id' => $plan['event']->id,
                'source' => $plan['source'],
                'project_id' => $plan['project_id'],
                'form_name' => $plan['event']->form_name ? mb_substr($plan['event']->form_name, 0, 255) : null,
                'enquired_at' => $plan['event']->created_at,
                'handled_at' => $plan['handled']?->completed_at,
                'handled_by' => $plan['handled']?->completed_by,
            ]);

            $activities->enquiredAgain($plan['lead'], null, $enquiry, $plan['event']->created_at);

            return $enquiry;
        });
    }

    /**
     * Leads that are lost now and enquired again without being answered:
     * the latest unanswered event for each.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function reopenCandidates(array $plans)
    {
        return collect($plans)
            ->filter(fn (array $plan) => $plan['handled'] === null && $plan['lead']->stage === 'lost')
            ->keyBy(fn (array $plan) => $plan['lead']->id);
    }

    private function report($events, array $plans, array $skipped, $reopens, bool $apply, bool $reopenLost): void
    {
        $plans = collect($plans);
        $verb = $apply ? '' : 'would be ';

        $this->newLine();
        $this->line("Events found: {$events->count()}");
        $this->line("Matched to a lead: {$plans->count()}");

        foreach ($skipped as $reason => $list) {
            $this->line('Skipped, '.$reason.': '.count($list).' (event ids '.collect($list)->pluck('id')->implode(', ').')');
        }

        $this->line("Open ({$verb}shown on the dashboard): ".$plans->whereNull('handled')->count());
        $this->line("Handled ({$verb}recorded as answered): ".$plans->whereNotNull('handled')->count());

        $this->newLine();
        $this->table(
            ['Source', 'Found', 'Matched', 'Open', 'Handled'],
            $events->groupBy('provider')->map(fn ($list, $provider) => [
                CrmTaxonomy::sourceLabel($provider),
                $list->count(),
                $plans->where('source', $provider)->count(),
                $plans->where('source', $provider)->whereNull('handled')->count(),
                $plans->where('source', $provider)->whereNotNull('handled')->count(),
            ])->values()->all(),
        );

        $lost = $plans->filter(fn (array $plan) => $plan['lead']->stage === 'lost')->unique(fn (array $plan) => $plan['lead']->id);

        $this->newLine();
        $this->line("Still Lost: {$lost->count()}");

        if ($lost->isNotEmpty()) {
            $this->table(
                ['Lead', 'Name', 'Mobile', 'Unanswered', 'Reopen'],
                $lost->map(fn (array $plan) => [
                    '#'.$plan['lead']->id,
                    $plan['lead']->full_name,
                    $plan['lead']->mobile_number,
                    $reopens->has($plan['lead']->id) ? 'yes' : 'no',
                    ! $reopens->has($plan['lead']->id) ? '—'
                        : ($reopenLost ? ($apply ? 'reopened' : 'would reopen') : 'not reopened (no --reopen-lost)'),
                ])->values()->all(),
            );
        }

        if (! $apply) {
            $this->newLine();
            $this->warn('Dry run: nothing was changed. Run again with --apply to write this.');
        }
    }
}
