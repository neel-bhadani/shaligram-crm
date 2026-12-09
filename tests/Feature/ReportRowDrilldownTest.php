<?php

namespace Tests\Feature;

use App\Models\ChannelPartner;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A leads-report row's Site visits, Bookings and Lost count events in the
 * range, on leads created at any time. Clicking the row has to open a Leads
 * list with every lead behind those numbers, not only the ones created in it.
 */
class ReportRowDrilldownTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Project $alpha;

    private ChannelPartner $partner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-06 12:00', 'Asia/Kolkata'));

        $this->admin = $this->user('admin', 'Admin');
        $this->alpha = Project::create(['name' => 'Alpha']);
        $this->partner = ChannelPartner::create(['name' => 'Dikshit Monapara', 'type' => 'broker', 'phone' => '9800000001']);
    }

    /** @return array<string, array{string, string}> */
    public static function outcomes(): array
    {
        return [
            'lost' => ['lost', 'lost'],
            'site visit' => ['site_visit_done', 'visits'],
            'booking' => ['booking_done', 'booked'],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_an_old_broker_lead_with_an_outcome_today_is_in_the_rows_list(string $outcome, string $column): void
    {
        $lead = $this->lead(now()->subDays(40), ['source' => 'broker', 'channel_partner_id' => $this->partner->id]);
        $this->event($lead, $outcome, now()->subHour());

        $props = $this->report(['group' => 'channel_partner', 'range' => 'today']);
        $row = collect($props['rows'])->firstWhere('key', (string) $this->partner->id);

        $this->assertSame(0, $row['total']);
        $this->assertSame(1, $row[$column]);
        $this->assertTrue($row['drillable']);

        $list = $this->list($this->drill($props, 'channel_partner', $row['key']));

        $this->assertSame([$lead->id], $this->ids($list));
        $this->assertSame('activity', $list['filters']['date_basis']);
        $this->assertSame(0, $this->list(['channel_partner_id' => $this->partner->id, 'range' => 'today'])['leads']['total'], 'the Created basis is unchanged');
    }

    public function test_a_broker_row_lists_both_new_leads_and_older_leads_visited_in_the_range(): void
    {
        $new = $this->lead(now()->subHour(), ['source' => 'broker', 'channel_partner_id' => $this->partner->id]);
        $old = $this->lead(now()->subDays(40), ['source' => 'broker', 'channel_partner_id' => $this->partner->id]);
        $this->event($old, 'site_visit_done', now()->subHours(2));

        $props = $this->report(['group' => 'channel_partner', 'range' => 'today']);
        $row = collect($props['rows'])->firstWhere('key', (string) $this->partner->id);

        $this->assertSame([1, 1], [$row['total'], $row['visits']]);
        $this->assertEqualsCanonicalizing([$new->id, $old->id], $this->ids($this->list($this->drill($props, 'channel_partner', $row['key']))));
    }

    public function test_every_rows_list_is_exactly_the_leads_behind_its_numbers(): void
    {
        $beta = Project::create(['name' => 'Beta']);
        $alice = $this->user('telecaller', 'Alice');
        $other = ChannelPartner::create(['name' => 'Shreeji', 'type' => 'broker', 'phone' => '9800000002']);

        $broker = ['source' => 'broker', 'channel_partner_id' => $this->partner->id];

        // behind today's numbers
        $behind = [
            $this->lead(now()->subHour(), $broker),
            $this->lead(now()->subHour(), ['source' => 'facebook', 'project_id' => $beta->id], $alice),
            $this->event($this->lead(now()->subDays(40), $broker, $alice), 'lost', now()->subHour()),
            $this->event($this->lead(now()->subDays(40), ['source' => 'broker', 'channel_partner_id' => $other->id, 'project_id' => $beta->id]), 'booking_done', now()->subHour()),
            $this->event($this->lead(now()->subDays(40), [], $alice), 'site_visit_done', now()->subHour()),
        ];

        // not behind them: an event yesterday, an outcome the report does not count, a deleted lead
        $this->event($this->lead(now()->subDays(40), $broker), 'lost', now()->subDay());
        $this->event($this->lead(now()->subDays(40), $broker, $alice), 'in_discussion', now()->subHour());
        $this->event($this->lead(now()->subDays(40), $broker), 'lost', now()->subHour())->delete();

        $column = ['source' => 'source', 'project' => 'project_id', 'assigned_to' => 'assigned_to', 'channel_partner' => 'channel_partner_id'];

        foreach ([$this->admin, $alice] as $as) {
            foreach ($column as $group => $attribute) {
                foreach ([null, $this->alpha->id] as $project) {
                    $props = $this->report(array_filter(['group' => $group, 'range' => 'today', 'project' => $project]), $as);

                    if (! array_key_exists($group, $props['options']['dimensions'])) {
                        continue;
                    }

                    foreach ($props['rows'] as $row) {
                        $expected = collect($behind)
                            ->filter(fn (Lead $lead) => (string) $lead->{$attribute} === $row['key'])
                            ->filter(fn (Lead $lead) => $as->is($this->admin) || $lead->assigned_to === $as->id)
                            // By project ignores the project filter
                            ->filter(fn (Lead $lead) => $project === null || $group === 'project' || $lead->project_id === $project)
                            ->pluck('id')->sort()->values()->all();

                        $context = "{$as->first_name}, $group {$row['label']}".($project ? ', Alpha only' : '');

                        if ($row['key'] === '__none__') {
                            $this->assertFalse($row['drillable'], $context);

                            continue;
                        }

                        $this->assertSame($expected !== [], $row['drillable'], $context);

                        if ($row['drillable']) {
                            $list = $this->list($this->drill($props, $group, $row['key']), $as);
                            $this->assertSame($expected, collect($this->ids($list))->sort()->values()->all(), $context);
                        }
                    }
                }
            }
        }
    }

    public function test_by_stage_still_drills_through_on_the_stage_updated_date(): void
    {
        $lead = $this->lead(now()->subDays(40), ['stage' => 'in_discussion', 'stage_changed_at' => now()->subHour()]);
        $this->event($this->lead(now()->subDays(40), ['stage' => 'lost', 'stage_changed_at' => now()->subDays(10)]), 'lost', now()->subHour());

        $props = $this->report(['group' => 'stage', 'range' => 'today']);
        $row = collect($props['rows'])->firstWhere('key', 'in_discussion');

        $list = $this->list($this->drill($props, 'stage', 'in_discussion'));

        $this->assertSame([$lead->id], $this->ids($list));
        $this->assertSame('stage', $list['filters']['date_basis']);
        $this->assertSame(1, $row['total']);
    }

    /* ---------------- helpers ---------------- */

    /**
     * The Leads page query a report row links to — Reports/Leads.vue's href().
     *
     * @return array<string, mixed>
     */
    private function drill(array $props, string $group, string $key): array
    {
        $filter = ['stage' => 'stage', 'source' => 'source', 'project' => 'project_id',
            'channel_partner' => 'channel_partner_id', 'assigned_to' => 'assigned_to'][$group];

        return array_filter([
            'from' => $props['range']['from'],
            'to' => $props['range']['to'],
            'project_id' => $props['filters']['project'] ?? null,
            $filter => $key,
            'date_basis' => $group === 'stage' ? 'stage' : 'activity',
        ], fn ($v) => $v !== null);
    }

    /** @return list<int> */
    private function ids(array $list): array
    {
        return array_column($list['leads']['data'], 'id');
    }

    /** @return array<string, mixed> */
    private function report(array $query, ?User $as = null): array
    {
        $response = $this->actingAs($as ?? $this->admin)->get('/reports/leads?'.http_build_query($query + ['reset' => 1]));
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    /** @return array<string, mixed> */
    private function list(array $query, ?User $as = null): array
    {
        $response = $this->actingAs($as ?? $this->admin)->get('/leads?'.http_build_query($query + ['reset' => 1]));
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    /** A completed follow-up that moved the lead to $outcome at $at. */
    private function event(Lead $lead, string $outcome, Carbon $at): Lead
    {
        Todo::create([
            'lead_id' => $lead->id,
            'assigned_to' => $lead->assigned_to ?? $this->admin->id,
            'scheduled_at' => $at->copy()->subHour(),
            'type' => 'call', 'status' => 'completed',
            'outcome_stage' => $outcome,
            'completed_at' => $at, 'completed_by' => $this->admin->id,
        ]);

        return $lead;
    }

    private function user(string $role, string $name): User
    {
        return User::create([
            'first_name' => $name, 'last_name' => 'Test',
            'email' => strtolower($name).'@example.test',
            'mobile_number' => (string) fake()->unique()->numberBetween(9000000000, 9999999999),
            'role' => $role, 'is_active' => true, 'password' => 'password',
        ]);
    }

    private function lead(Carbon $createdAt, array $attributes = [], ?User $owner = null): Lead
    {
        $lead = Lead::create($attributes + [
            'first_name' => 'Meera', 'last_name' => 'Sharma',
            'mobile_number' => (string) fake()->unique()->numberBetween(9000000000, 9999999999),
            'project_id' => $this->alpha->id, 'source' => 'walk_in',
            'stage' => 'in_discussion', 'assigned_to' => ($owner ?? $this->admin)->id,
            'created_by' => $this->admin->id,
        ]);

        $lead->forceFill(['created_at' => $createdAt])->save();

        return $lead;
    }
}
