<?php

namespace Tests\Feature;

use App\Models\ChannelPartner;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\LeadFollowUpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * By stage counts leads by the date their current stage was set, and every
 * leads-report row drills into a Leads page list of exactly the same size,
 * with the same IST day boundaries on both pages.
 */
class ReportStageDateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Project $alpha;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-06 12:00', 'Asia/Kolkata'));

        $this->admin = $this->user('admin', 'Admin');
        $this->alpha = Project::create(['name' => 'Alpha']);
    }

    /* ---------------- By stage: stage-updated date ---------------- */

    public function test_a_lead_created_long_ago_and_moved_today_counts_today_under_its_new_stage(): void
    {
        $lead = $this->lead(now()->subDays(40), ['stage' => 'site_visit_done']);

        $this->actingAs($this->admin);
        app(LeadFollowUpService::class)->changeStage($lead, 'site_visit_scheduled');

        $props = $this->report(['group' => 'stage', 'range' => 'today']);
        $rows = collect($props['rows'])->keyBy('key');

        $this->assertSame(1, $rows['site_visit_scheduled']['total']);
        $this->assertSame(0, $rows['site_visit_done']['total']);
        $this->assertSame(1, $props['totals']['total']);

        $list = $this->list($this->drill($props, 'stage', 'site_visit_scheduled'));

        $this->assertSame(1, $list['leads']['total']);
        $this->assertSame($lead->id, $list['leads']['data'][0]['id']);
        $this->assertSame('stage', $list['filters']['date_basis'], 'kept although the stage is not Lost');
        $this->assertSame(0, $this->list(['date_basis' => '', 'stage' => 'site_visit_scheduled', 'range' => 'today'])['leads']['total'], 'on created date it is not today');
    }

    public function test_a_lead_created_today_counts_today_under_its_first_stage(): void
    {
        $this->lead(now()->subHour(), ['stage' => 'fresh', 'stage_changed_at' => now()->subHour()]);
        // a lead from before stage_changed_at existed falls back to created_at
        $this->lead(now()->subHours(2), ['stage' => 'fresh']);

        $rows = collect($this->report(['group' => 'stage', 'range' => 'today'])['rows'])->keyBy('key');

        $this->assertSame(2, $rows['fresh']['total']);
    }

    public function test_a_stage_changed_yesterday_is_not_in_today(): void
    {
        $this->lead(now()->subDays(40), ['stage' => 'in_discussion', 'stage_changed_at' => now()->subDay()]);

        $this->assertSame(0, $this->report(['group' => 'stage', 'range' => 'today'])['totals']['total']);

        $yesterday = now()->subDay()->toDateString();
        $this->assertSame(1, $this->report(['group' => 'stage', 'from' => $yesterday, 'to' => $yesterday])['totals']['total']);
    }

    public function test_other_groupings_still_count_by_created_date(): void
    {
        $this->lead(now()->subDays(40), ['stage' => 'in_discussion', 'stage_changed_at' => now()]);
        $this->lead(now(), ['stage' => 'fresh', 'stage_changed_at' => now()]);

        foreach (['source', 'project', 'assigned_to', 'channel_partner', 'floor'] as $group) {
            $this->assertSame(1, $this->report(['group' => $group, 'range' => 'today'])['totals']['total'], "by $group");
        }

        $this->assertSame(2, $this->report(['group' => 'stage', 'range' => 'today'])['totals']['total']);
    }

    /* ---------------- report and Leads page agree ---------------- */

    public function test_every_drillable_row_matches_the_leads_page_it_opens(): void
    {
        $beta = Project::create(['name' => 'Beta']);
        $archived = Project::create(['name' => 'Gamma', 'is_active' => false]);
        $alice = $this->user('telecaller', 'Alice');
        $partner = ChannelPartner::create(['name' => 'Shreeji', 'type' => 'broker', 'phone' => '9800000001']);

        $this->lead(now()->subDays(3), ['source' => 'broker', 'channel_partner_id' => $partner->id]);
        $this->lead(now()->subDays(50), ['stage' => 'site_visit_done', 'stage_changed_at' => now()->subDays(2)]);
        $this->lead(now()->subDays(5), ['stage' => 'fresh', 'project_id' => $beta->id], $alice);
        $this->lead(now()->subDays(6), ['project_id' => $archived->id, 'source' => 'facebook'], $alice);
        $this->lead(now()->subDays(40), ['stage' => 'lost']);
        $this->lead(now()->subDays(1), ['stage' => 'booking_done', 'assigned_to' => null]);
        $this->lead(now()->subDays(2))->delete();

        foreach ([$this->admin, $alice] as $as) {
            foreach (['stage', 'source', 'project', 'assigned_to', 'channel_partner'] as $group) {
                foreach ([[], ['project' => $this->alpha->id]] as $narrow) {
                    $props = $this->report(['group' => $group, 'range' => '30'] + $narrow, $as);

                    if (! array_key_exists($group, $props['options']['dimensions'])) {
                        continue;
                    }

                    $base = $this->drill($props, $group, null);
                    $this->assertSame($props['totals']['total'], $this->list($base, $as)['leads']['total'], "$group total");

                    foreach ($props['rows'] as $row) {
                        if ($row['drillable']) {
                            $this->assertSame(
                                $row['total'],
                                $this->list($this->drill($props, $group, $row['key']), $as)['leads']['total'],
                                "{$as->first_name}, $group {$row['label']}",
                            );
                        }
                    }
                }
            }
        }
    }

    public function test_ist_day_boundaries_are_the_same_on_both_pages(): void
    {
        $this->assertSame('Asia/Kolkata', config('app.timezone'));

        $day = fn (string $time) => Carbon::parse($time, 'Asia/Kolkata');

        $this->lead($day('2026-09-05 23:30'));
        $this->lead($day('2026-09-06 00:30'));
        $this->lead($day('2026-09-06 23:30'));
        $this->lead($day('2026-09-07 00:30'));
        // stage moved late yesterday: in yesterday's By stage, not today's
        $this->lead($day('2026-08-01 10:00'), ['stage_changed_at' => $day('2026-09-05 23:59')]);

        $windows = [
            'today' => [['range' => 'today'], 2, 0],
            'yesterday' => [['from' => '2026-09-05', 'to' => '2026-09-05'], 1, 1],
            'last 7 days' => [['range' => '7'], 3, 1],
            'last 30 days' => [['range' => '30'], 3, 1],
            'this month' => [['from' => '2026-09-01', 'to' => '2026-09-06'], 3, 1],
        ];

        foreach ($windows as $name => [$window, $created, $moved]) {
            $this->assertSame($created, $this->report(['group' => 'source'] + $window)['totals']['total'], "report, $name");
            $this->assertSame($created, $this->list($window)['leads']['total'], "leads page, $name");

            $this->assertSame($created + $moved, $this->report(['group' => 'stage'] + $window)['totals']['total'], "report by stage, $name");
            $this->assertSame($created + $moved, $this->list($window + ['date_basis' => 'stage'])['leads']['total'], "leads page stage updated, $name");
        }
    }

    /* ---------------- helpers ---------------- */

    /**
     * The Leads page query a report row links to — Reports/Leads.vue's href().
     *
     * @return array<string, mixed>
     */
    private function drill(array $props, string $group, ?string $key): array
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
