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
 * The leads report's project filter, the dropped No phone / No contact columns,
 * and By channel partner listing only the partners with leads.
 */
class ReportProjectFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $alice;

    private Project $alpha;

    private Project $beta;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-06 12:00'));

        $this->admin = $this->user('admin', 'Admin');
        $this->alice = $this->user('telecaller', 'Alice');

        $this->alpha = Project::create(['name' => 'Alpha']);
        $this->beta = Project::create(['name' => 'Beta']);
    }

    /* ---------------- the project filter ---------------- */

    public function test_by_stage_and_by_source_count_only_the_selected_projects_leads(): void
    {
        $a = $this->lead($this->alpha, now()->subDays(2), ['source' => 'broker', 'stage' => 'fresh']);
        $this->history($a, 'booking_done', now());
        // an older Alpha lead whose visit lands in the range
        $old = $this->lead($this->alpha, now()->subDays(90), ['source' => 'facebook']);
        $this->history($old, 'site_visit_done', now());

        $b = $this->lead($this->beta, now()->subDays(2), ['source' => 'broker', 'stage' => 'fresh']);
        $this->history($b, 'booking_done', now());
        $this->history($b, 'lost', now());

        foreach (['stage', 'source'] as $group) {
            $props = $this->page(['group' => $group, 'project' => $this->alpha->id]);

            $this->assertSame((string) $this->alpha->id, (string) $props['filters']['project']);
            $this->assertSame(
                ['total' => 1, 'visits' => 1, 'booked' => 1, 'lost' => 0],
                $this->figures($props['totals']),
                "by $group, only Alpha's intake and history",
            );

            foreach (['total', 'visits', 'booked', 'lost'] as $key) {
                $this->assertSame($props['totals'][$key], array_sum(array_column($props['rows'], $key)));
            }

            $all = $this->page(['group' => $group]);

            $this->assertSame(
                ['total' => 2, 'visits' => 1, 'booked' => 2, 'lost' => 1],
                $this->figures($all['totals']),
                "by $group, all projects is everything as before",
            );
        }

        $rows = collect($this->page(['group' => 'source', 'project' => $this->alpha->id])['rows'])->keyBy('key');
        $this->assertSame(1, $rows['broker']['total']);
        $this->assertSame(1, $rows['broker']['booked']);
        $this->assertSame(1, $rows['facebook']['visits']);
    }

    public function test_the_filter_narrows_the_multi_value_rows_and_totals(): void
    {
        $this->lead($this->alpha, now()->subDay(), ['preferred_floors' => ['1']]);
        $this->lead($this->beta, now()->subDay(), ['preferred_floors' => ['1']]);

        $props = $this->page(['group' => 'floor', 'project' => $this->alpha->id]);

        $this->assertSame(1, $props['totals']['total']);
        $this->assertSame(1, collect($props['rows'])->keyBy('key')['1']['total']);
    }

    public function test_by_project_ignores_the_filter(): void
    {
        $this->lead($this->alpha, now()->subDay());
        $this->lead($this->beta, now()->subDay());

        $rows = collect($this->page(['group' => 'project', 'project' => $this->alpha->id])['rows'])->keyBy('key');

        $this->assertSame(1, $rows[$this->alpha->id]['total']);
        $this->assertSame(1, $rows[$this->beta->id]['total'], 'every project is still a row');
    }

    public function test_the_filter_is_remembered_across_visits(): void
    {
        $this->lead($this->alpha, now()->subDay());
        $this->lead($this->beta, now()->subDay());

        $this->page(['group' => 'source', 'project' => $this->alpha->id]);

        // a sidebar link: a grouping, no reset
        $props = $this->actingAs($this->admin)->get('/reports/leads?group=stage')->viewData('page')['props'];

        $this->assertSame(1, $props['totals']['total']);
    }

    public function test_an_invalid_or_archived_project_falls_back_to_all(): void
    {
        $archived = Project::create(['name' => 'Gamma', 'is_active' => false]);

        $this->lead($this->alpha, now()->subDay());
        $this->lead($archived, now()->subDay());

        foreach ([999999, 'abc', $archived->id] as $bad) {
            $props = $this->page(['group' => 'source', 'project' => $bad]);

            $this->assertArrayNotHasKey('project', $props['filters']);
            $this->assertSame(2, $props['totals']['total']);
        }
    }

    public function test_the_project_list_is_the_users_visible_active_projects_only(): void
    {
        Project::create(['name' => 'Gamma', 'is_active' => false]);

        $props = $this->page(['group' => 'source'], $this->alice);

        $this->assertSame(
            [['id' => $this->alpha->id, 'name' => 'Alpha'], ['id' => $this->beta->id, 'name' => 'Beta']],
            $props['options']['projects'],
            'id and name only, no archived project',
        );

        $this->assertArrayNotHasKey('projects', $this->followUps()['options']);
    }

    public function test_a_telecaller_can_only_pick_their_visible_projects_and_sees_only_their_leads(): void
    {
        $this->lead($this->alpha, now()->subDay(), owner: $this->alice);
        $this->lead($this->alpha, now()->subDay(), owner: $this->admin);
        $this->lead($this->beta, now()->subDay(), owner: $this->alice);

        $props = $this->page(['group' => 'source', 'project' => $this->alpha->id], $this->alice);

        $this->assertSame(1, $props['totals']['total'], 'their own Alpha lead, not the admin one');

        $archived = Project::create(['name' => 'Gamma', 'is_active' => false]);
        $props = $this->page(['group' => 'source', 'project' => $archived->id], $this->alice);

        $this->assertArrayNotHasKey('project', $props['filters']);
        $this->assertSame(2, $props['totals']['total']);
    }

    public function test_a_salesperson_tied_to_one_project_cannot_pick_another(): void
    {
        $sam = $this->user('salesperson', 'Sam');
        $sam->projects()->attach($this->alpha);

        $this->lead($this->alpha, now()->subDay(), owner: $sam);

        $props = $this->page(['group' => 'source', 'project' => $this->beta->id], $sam);

        $this->assertSame([['id' => $this->alpha->id, 'name' => 'Alpha']], $props['options']['projects']);
        $this->assertArrayNotHasKey('project', $props['filters'], 'Beta is not theirs to pick');
        $this->assertSame(1, $props['totals']['total']);
    }

    public function test_a_drill_down_with_the_project_lands_on_the_same_population(): void
    {
        $this->lead($this->alpha, now()->subDay(), ['source' => 'broker']);
        $this->lead($this->alpha, now()->subDay(), ['source' => 'broker']);
        $this->lead($this->beta, now()->subDay(), ['source' => 'broker']);

        $report = $this->page(['group' => 'source', 'project' => $this->alpha->id]);
        $row = collect($report['rows'])->keyBy('key')['broker'];

        // the link Leads.vue builds: the row's own filter plus project_id
        $leads = $this->actingAs($this->admin)->get('/leads?'.http_build_query([
            'reset' => 1, 'from' => $report['range']['from'], 'to' => $report['range']['to'],
            'project_id' => $report['filters']['project'], 'source' => 'broker',
        ]))->viewData('page')['props'];

        $this->assertSame(2, $row['total']);
        $this->assertSame($row['total'], $leads['leads']['total']);
    }

    /* ---------------- columns ---------------- */

    public function test_no_phone_no_contact_and_conversion_are_gone_and_the_counts_are_unchanged(): void
    {
        $a = $this->lead($this->alpha, now()->subDay(), ['source' => 'broker', 'mobile_number' => null, 'email' => null]);
        $this->lead($this->alpha, now()->subDay(), ['source' => 'broker']);
        $this->history($a, 'site_visit_done', now()->subDay());
        $this->history($a, 'booking_done', now());
        // a booking off an older lead: counted in Bookings, not in Leads
        $old = $this->lead($this->alpha, now()->subDays(90), ['source' => 'facebook']);
        $this->history($old, 'booking_done', now());
        $this->history($this->lead($this->alpha, now()->subDay(), ['source' => 'facebook']), 'lost', now());

        foreach (['source', 'stage', 'project', 'channel_partner', 'floor'] as $group) {
            $props = $this->page(['group' => $group]);

            foreach ([...$props['rows'], $props['totals']] as $figures) {
                foreach (['no_phone', 'no_contact', 'conversion'] as $gone) {
                    $this->assertArrayNotHasKey($gone, $figures, "$gone must not be sent when grouped by $group");
                }
            }
        }

        $props = $this->page(['group' => 'source']);
        $rows = collect($props['rows'])->keyBy('key');

        $this->assertSame(['total' => 2, 'visits' => 1, 'booked' => 1, 'lost' => 0], $this->figures($rows['broker']));
        $this->assertSame(['total' => 1, 'visits' => 0, 'booked' => 1, 'lost' => 1], $this->figures($rows['facebook']));
        $this->assertSame(['total' => 3, 'visits' => 1, 'booked' => 2, 'lost' => 1], $this->figures($props['totals']));
        $this->assertEquals(66.7, $rows['broker']['share'], 'the share column is untouched');
    }

    /* ---------------- by channel partner ---------------- */

    public function test_by_channel_partner_lists_only_partners_with_leads_and_no_partner_last(): void
    {
        $idle = $this->partner('Idle Broker');
        $busy = $this->partner('Busy Broker');
        $late = $this->partner('Booked Broker');

        $this->lead($this->alpha, now()->subDay(), ['source' => 'broker', 'channel_partner_id' => $busy->id]);
        $this->lead($this->alpha, now()->subDay(), ['source' => 'broker', 'channel_partner_id' => $busy->id]);
        // created before the range, booked inside it: a non-zero row
        $this->history(
            $this->lead($this->alpha, now()->subDays(90), ['source' => 'broker', 'channel_partner_id' => $late->id]),
            'booking_done',
            now(),
        );
        // and one for the idle broker outside the range
        $this->lead($this->alpha, now()->subDays(90), ['source' => 'broker', 'channel_partner_id' => $idle->id]);
        $this->lead($this->alpha, now()->subDay(), ['source' => 'walk_in']);
        $this->lead($this->alpha, now()->subDay(), ['source' => 'walk_in']);
        $this->lead($this->alpha, now()->subDay(), ['source' => 'walk_in']);

        $props = $this->page(['group' => 'channel_partner']);
        $keys = array_column($props['rows'], 'key');

        $this->assertNotContains((string) $idle->id, $keys);
        $this->assertSame([(string) $busy->id, (string) $late->id, '__none__'], $keys);

        $bySource = $this->page(['group' => 'source'])['totals'];
        $this->assertSame($this->figures($bySource), $this->figures($props['totals']), 'totals unchanged');
        $this->assertSame(5, $props['totals']['total']);
    }

    public function test_no_partner_row_is_dropped_when_it_is_empty_too(): void
    {
        $this->partner('Idle Broker');

        $this->assertSame([], $this->page(['group' => 'channel_partner'])['rows']);
    }

    public function test_other_groupings_still_zero_fill(): void
    {
        $this->lead($this->alpha, now()->subDay(), ['source' => 'walk_in']);

        $rows = collect($this->page(['group' => 'source'])['rows'])->keyBy('key');

        $this->assertSame(array_keys(config('crm.sources')), $rows->keys()->all());
        $this->assertSame(0, $rows['hoarding']['total']);
    }

    /* ---------------- helpers ---------------- */

    /** @return array<string, mixed> the Leads report props, reset first */
    private function page(array $query, ?User $as = null): array
    {
        $response = $this->actingAs($as ?? $this->admin)
            ->get('/reports/leads?'.http_build_query($query + ['range' => '30', 'reset' => 1]));

        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    /** @return array<string, mixed> */
    private function followUps(): array
    {
        return $this->actingAs($this->admin)->get('/reports/followups?reset=1')->viewData('page')['props'];
    }

    /** @return array{total: int, visits: int, booked: int, lost: int} */
    private function figures(array $figures): array
    {
        return array_intersect_key($figures, array_flip(['total', 'visits', 'booked', 'lost']));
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

    private function partner(string $name): ChannelPartner
    {
        return ChannelPartner::create([
            'name' => $name, 'type' => 'broker',
            'phone' => (string) fake()->unique()->numberBetween(9000000000, 9999999999),
        ]);
    }

    private function lead(Project $project, Carbon $createdAt, array $attributes = [], ?User $owner = null): Lead
    {
        $lead = Lead::create($attributes + [
            'first_name' => 'Meera', 'last_name' => 'Sharma',
            'mobile_number' => (string) fake()->unique()->numberBetween(9000000000, 9999999999),
            'project_id' => $project->id, 'source' => 'walk_in',
            'stage' => 'in_discussion', 'assigned_to' => ($owner ?? $this->admin)->id,
            'created_by' => $this->admin->id,
        ]);

        $lead->forceFill(['created_at' => $createdAt])->save();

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
