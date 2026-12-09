<?php

namespace Tests\Feature;

use App\Models\ChannelPartner;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Every number on the leads report opens exactly the leads it counts.
 *
 * The links are built from what the report sends — `links[column]` plus the
 * row's `drill` filter — so these tests follow them the way the page does and
 * compare the Leads page's total with the number that was clicked.
 */
class ReportDrilldownTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNS = ['total', 'visits', 'booked', 'lost'];

    private User $admin;

    private User $alice;

    private User $bob;

    private Project $alpha;

    private Project $beta;

    private ChannelPartner $ravi;

    private ChannelPartner $shreeji;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-06 12:00'));

        $this->admin = $this->user('admin', 'Admin');
        $this->alice = $this->user('telecaller', 'Alice');
        $this->bob = $this->user('telecaller', 'Bob');

        $this->alpha = Project::create(['name' => 'Alpha']);
        $this->beta = Project::create(['name' => 'Beta']);

        $this->shreeji = ChannelPartner::create(['name' => 'Shreeji Realty', 'type' => 'firm', 'phone' => '9811111111']);
        $this->ravi = ChannelPartner::create(['name' => 'Ravi Kumar', 'type' => 'broker', 'phone' => '9822222222', 'parent_id' => $this->shreeji->id]);
    }

    public function test_a_broker_lead_booked_today_opens_from_the_bookings_number(): void
    {
        $lead = $this->lead($this->alice, now()->subDays(40), [
            'source' => 'broker', 'channel_partner_id' => $this->ravi->id, 'stage' => 'booking_done',
        ]);
        $this->history($lead, 'booking_done', now());

        $props = $this->page('/reports/leads', ['group' => 'channel_partner', 'range' => 'today']);
        $row = collect($props['rows'])->firstWhere('key', (string) $this->ravi->id);

        $this->assertSame(0, $row['total']);
        $this->assertSame(1, $row['booked']);

        // the link the row used to have: created today, so nothing
        $this->assertSame([], $this->listIds(array_merge($props['links']['total'], $row['drill'])));
        // the Bookings number's link: the one lead it counts
        $this->assertSame([$lead->id], $this->listIds(array_merge($props['links']['booked'], $row['drill'])));
        $this->assertSame([$lead->id], $this->listIds($props['links']['booked']), 'the totals row');
    }

    public function test_every_number_equals_the_list_it_opens(): void
    {
        $this->scenario();

        foreach ([$this->admin, $this->alice] as $as) {
            $dimensions = array_keys($this->page('/reports/leads', [], $as)['options']['dimensions']);

            foreach ($dimensions as $dimension) {
                foreach ([null, $this->alpha->id] as $project) {
                    $props = $this->page('/reports/leads', array_filter([
                        'group' => $dimension, 'range' => '30', 'project' => $project,
                    ]), $as);

                    $context = "{$as->first_name}, by $dimension".($project ? ', Alpha only' : '');

                    foreach (self::COLUMNS as $column) {
                        $this->assertSame(
                            $props['totals'][$column],
                            $this->listTotal($props['links'][$column], $as),
                            "$context, totals $column",
                        );

                        foreach ($props['rows'] as $row) {
                            if ($row['drill'] === null) {
                                continue;
                            }

                            $this->assertSame(
                                $row[$column],
                                $this->listTotal(array_merge($props['links'][$column], $row['drill']), $as),
                                "$context, {$row['label']} $column",
                            );
                        }
                    }
                }
            }
        }
    }

    public function test_every_grouping_with_a_lead_filter_drills_through(): void
    {
        $this->scenario();

        foreach (['stage', 'source', 'project', 'channel_partner', 'assigned_to'] as $dimension) {
            $rows = $this->page('/reports/leads', ['group' => $dimension, 'range' => '30'])['rows'];

            $this->assertNotEmpty(
                array_filter($rows, fn (array $row) => $row['drill'] !== null && $row['booked'] > 0),
                "by $dimension has a booked row to open",
            );
        }
    }

    public function test_a_lead_reaching_a_stage_twice_counts_once_on_both_pages(): void
    {
        $lead = $this->lead($this->alice, now()->subDays(60), ['source' => 'facebook']);
        $this->history($lead, 'site_visit_done', now()->subDays(3));
        $this->history($lead, 'site_visit_done', now()->subDay());

        $props = $this->page('/reports/leads', ['group' => 'source', 'range' => '30']);
        $row = collect($props['rows'])->firstWhere('key', 'facebook');

        $this->assertSame(1, $row['visits']);
        $this->assertSame([$lead->id], $this->listIds(array_merge($props['links']['visits'], $row['drill'])));
    }

    public function test_rows_without_a_lead_page_filter_open_nothing(): void
    {
        $this->lead(null, now()->subDays(2), ['source' => 'walk_in']);

        $partners = collect($this->page('/reports/leads', ['group' => 'channel_partner', 'range' => '30'])['rows'])->keyBy('key');
        $owners = collect($this->page('/reports/leads', ['group' => 'assigned_to', 'range' => '30'])['rows'])->keyBy('key');

        $this->assertSame(1, $partners['__none__']['total']);
        $this->assertNull($partners['__none__']['drill']);
        $this->assertSame(1, $owners['__none__']['total']);
        $this->assertNull($owners['__none__']['drill']);
    }

    public function test_marked_lost_with_the_lost_chip_is_the_by_stage_lost_row(): void
    {
        $stillLost = $this->lead($this->alice, now()->subDays(60), ['stage' => 'lost']);
        $reopened = $this->lead($this->alice, now()->subDays(60), ['stage' => 'in_discussion']);
        $this->history($stillLost, 'lost', now()->subDays(2));
        $this->history($reopened, 'lost', now()->subDays(2));

        $window = ['from' => '2026-08-08', 'to' => '2026-09-06', 'date_basis' => 'lost'];

        $this->assertSame([$stillLost->id, $reopened->id], $this->listIds($window));
        $this->assertSame([$stillLost->id], $this->listIds($window + ['stage' => 'lost']));
    }

    /**
     * Leads across every dimension, with history inside and outside the
     * window, on leads created inside and outside it, owned by both
     * telecallers and by nobody.
     */
    private function scenario(): void
    {
        $old = now()->subDays(45);
        $recent = now()->subDays(5);

        $a = $this->lead($this->alice, $old, ['source' => 'broker', 'channel_partner_id' => $this->ravi->id, 'stage' => 'booking_done']);
        $this->history($a, 'site_visit_done', now()->subDays(40));
        $this->history($a, 'booking_done', now()->subDays(2));

        $b = $this->lead($this->alice, $recent, ['source' => 'broker', 'channel_partner_id' => $this->shreeji->id, 'stage' => 'site_visit_done', 'project_id' => $this->beta->id]);
        $this->history($b, 'site_visit_done', now()->subDays(4));
        $this->history($b, 'site_visit_done', now()->subDays(1));

        $c = $this->lead($this->bob, $recent, ['source' => 'facebook', 'stage' => 'in_discussion']);
        $this->history($c, 'lost', now()->subDays(3));

        $d = $this->lead($this->bob, $old, ['source' => 'facebook', 'stage' => 'lost', 'project_id' => $this->beta->id]);
        $this->history($d, 'site_visit_done', now()->subDays(10));
        $this->history($d, 'lost', now()->subDays(1));

        $e = $this->lead(null, $recent, ['source' => 'walk_in', 'stage' => 'booking_done']);
        $this->history($e, 'booking_done', now()->subDay());

        $f = $this->lead($this->alice, now()->subDays(100), ['source' => 'referral', 'stage' => 'booking_done']);
        $this->history($f, 'booking_done', now()->subDays(90));

        $this->lead($this->alice, $recent, ['source' => 'broker', 'channel_partner_id' => $this->ravi->id, 'stage' => 'fresh']);
    }

    private function listTotal(array $query, ?User $as = null): int
    {
        return $this->page('/leads', array_filter($query, fn ($v) => $v !== null), $as)['leads']['total'];
    }

    /** @return list<int> */
    private function listIds(array $query): array
    {
        return collect($this->page('/leads', array_filter($query, fn ($v) => $v !== null))['leads']['data'])
            ->pluck('id')->sort()->values()->all();
    }

    private function page(string $url, array $query = [], ?User $as = null): array
    {
        $response = $this->actingAs($as ?? $this->admin)
            ->get($url.'?'.http_build_query($query + ['reset' => 1]));

        $response->assertOk();

        return $response->viewData('page')['props'];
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

    private function lead(?User $owner, Carbon $createdAt, array $attributes = []): Lead
    {
        $lead = Lead::create($attributes + [
            'first_name' => 'Meera', 'last_name' => 'Sharma',
            'mobile_number' => (string) fake()->unique()->numberBetween(9000000000, 9999999999),
            'project_id' => $this->alpha->id, 'source' => 'walk_in',
            'stage' => 'in_discussion', 'assigned_to' => $owner?->id,
            'created_by' => $this->admin->id,
        ]);

        $lead->forceFill(['created_at' => $createdAt, 'stage_changed_at' => $createdAt])->save();

        return $lead;
    }

    private function history(Lead $lead, string $stage, Carbon $completedAt): Todo
    {
        return Todo::create([
            'lead_id' => $lead->id,
            'assigned_to' => $lead->assigned_to ?? $this->admin->id,
            'scheduled_at' => $completedAt->copy()->subHour(),
            'type' => 'call', 'status' => 'completed',
            'outcome_stage' => $stage, 'completed_at' => $completedAt,
        ]);
    }
}
