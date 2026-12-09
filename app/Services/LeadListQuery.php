<?php

namespace App\Services;

use App\Http\Controllers\Concerns\ResolvesDateRange;
use App\Models\Lead;
use App\Models\User;
use App\Support\CrmTaxonomy;
use App\Support\RecordSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * The leads list, as a query. One method, so the list on screen and anything
 * that acts on "everything matching this filter" — the bulk WhatsApp send —
 * are the same query, not two that have to agree.
 *
 * visibleTo() is inside it, and the model's soft-delete scope comes along,
 * so a deleted lead or one this user cannot see is never in it.
 */
class LeadListQuery
{
    use ResolvesDateRange;

    /**
     * "Dates apply to", beyond the default Created (leads.created_at):
     *
     *   stage            the lead's current stage was set in the window —
     *                    Lead::scopeStageSetBetween()
     *   site_visit_done  } the lead reached that stage in the window, whatever
     *   booking_done     } stage it is in now — Lead::scopeReachedStageBetween(),
     *   lost             } the leads report's own history query
     *
     * The stage filter keeps its one meaning under every basis: the stage the
     * lead is in now. So "Marked lost" with no stage is every lead lost in the
     * window, reopened ones included, and with the Lost chip it is the ones
     * still lost — the two numbers the leads report prints in its Lost column
     * for the whole range and for its Lost row.
     */
    public const DATE_BASES = ['stage', ...Lead::REACHED_STAGES];

    public function __construct(private LossEvents $losses) {}

    /**
     * The filters the leads page owns, as validation rules. The page and the
     * bulk send resolve the same session state with the same rules.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:100'],
            // every key, not only the active ones: filtering a list is
            // reading, and a lead filed under a retired stage is still a
            // lead somebody may want to narrow to
            'stage' => ['sometimes', 'string', Rule::in(CrmTaxonomy::stageKeys())],
            'project_id' => ['sometimes', 'integer', 'min:1'],
            'source' => ['sometimes', 'string', Rule::in(CrmTaxonomy::sourceKeys())],
            'channel_partner_id' => ['sometimes', 'integer', 'min:1'],
            'assigned_to' => ['sometimes', 'integer', 'min:1'],
            // which date the window reads — see self::DATE_BASES
            'date_basis' => ['sometimes', 'string', Rule::in(['created', ...self::DATE_BASES])],
        ] + $this->losses->rules() + $this->dateRangeRules();
    }

    /**
     * What a validator cannot say about the filters.
     *
     * Created is the default, so it is not stored. A reason only means
     * something about a loss: it is kept while the stage is Lost (the lead's
     * current reason) or the dates are on the loss (that loss's reason), and
     * dropped otherwise, so a filter nobody can see never narrows the list.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function normalise(array $state): array
    {
        $state = $this->sanitiseDates($state);

        if (! in_array($state['date_basis'] ?? null, self::DATE_BASES, true)) {
            unset($state['date_basis']);
        }

        if (($state['stage'] ?? null) !== 'lost' && ! $this->byLossDate($state)) {
            unset($state['reason']);
        }

        return $state;
    }

    /** Whether the reason filter reads the loss in the window, not leads.reason. */
    private function byLossDate(array $filters): bool
    {
        return ($filters['date_basis'] ?? null) === 'lost';
    }

    /**
     * Every filter applied except the stage. The stage chips count over this,
     * so selecting "Lost" does not make the other chips read zero.
     *
     * @param  array<string, mixed>  $filters  as resolved by the leads page
     */
    public function withoutStage(User $user, array $filters): Builder
    {
        [$from, $to] = $this->dateWindow($filters);

        // no dates, no basis: every basis is a reading of the window
        $basis = $from ? ($filters['date_basis'] ?? 'created') : null;

        return Lead::visibleTo($user)
            /*
             | "Dates apply to: Reached …" / "Marked lost" — the window is on
             | the milestone, not on arrival, through the scope the leads report
             | counts with. It is the only date clause then: a lead booked this
             | week that arrived last year is in the list.
             */
            ->when(in_array($basis, Lead::REACHED_STAGES, true), fn ($q) => $q->reachedStageBetween($basis, $from, $to))
            // a reason under Marked lost is the reason on that loss — the
            // LossEvents query the loss-reason report counts with
            ->when($basis === 'lost' && ($filters['reason'] ?? null), fn ($q) => $this->losses->narrowLeads($q, $from, $to, $filters['reason']))
            ->tap(fn (Builder $q) => RecordSearch::apply($q, $filters['search'] ?? null,
                ['first_name', 'middle_name', 'last_name', 'mobile_number', 'alternate_mobile_number', 'email'],
                ['first_name', 'middle_name', 'last_name'], ['mobile_number', 'alternate_mobile_number']))
            ->when($filters['project_id'] ?? null, fn ($q, $v) => $q->where('project_id', $v))
            ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            // where the leads report's "By channel partner" rows drill through to
            ->when($filters['channel_partner_id'] ?? null, fn ($q, $v) => $q->where('channel_partner_id', $v))
            ->when($filters['assigned_to'] ?? null, fn ($q, $v) => $q->where('assigned_to', $v))
            // "Dates apply to: Stage updated" — the leads report's By stage Leads
            ->when($basis === 'stage', fn ($q) => $q->stageSetBetween($from, $to))
            // one clause, both bounds, on real datetimes rather than DATE() —
            // see dateWindow() for why the boundaries are built where they are
            ->when($basis === 'created', fn ($q) => $q->whereBetween('created_at', [$from, $to]));
    }

    /**
     * The list exactly as the page shows it, stage included.
     *
     * @param  array<string, mixed>  $filters
     */
    public function filtered(User $user, array $filters): Builder
    {
        [$from] = $this->dateWindow($filters);

        return $this->withoutStage($user, $filters)
            // the stage the lead is in now, under every date basis
            ->when($filters['stage'] ?? null, fn ($q, $v) => $q->where('stage', $v))
            // the lead's current reason: a question about where it stands now.
            // Under Marked lost the reason was the loss's, in withoutStage().
            ->unless($from && $this->byLossDate($filters), fn ($q) => $this->losses->whereReason($q, 'reason', $filters['reason'] ?? null));
    }
}
