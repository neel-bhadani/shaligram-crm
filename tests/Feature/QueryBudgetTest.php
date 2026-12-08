<?php

namespace Tests\Feature;

use App\Models\ChannelPartner;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The leads list and the dashboard run a fixed number of queries however many
 * leads are on the page, so an N+1 cannot creep back in unnoticed.
 */
class QueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    /** Generous ceilings: today the pages run 26 and 23 queries. */
    private const LEADS_INDEX_MAX = 30;

    private const DASHBOARD_MAX = 30;

    private User $admin;

    /** @var list<User> */
    private array $staff = [];

    /** @var list<Project> */
    private array $projects = [];

    /** @var list<ChannelPartner> */
    private array $partners = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-06 12:00'));

        $this->admin = $this->user('admin', 'Admin');
        $this->staff = [$this->user('telecaller', 'Tara'), $this->user('salesperson', 'Sam'), $this->admin];

        foreach (['Alpha', 'Beta'] as $name) {
            $project = Project::create(['name' => $name]);
            $project->salespeople()->attach($this->staff[1]->id);
            $this->projects[] = $project;
        }

        foreach (['One', 'Two'] as $i => $name) {
            $this->partners[] = ChannelPartner::create(['name' => "Broker $name", 'type' => 'broker', 'phone' => '980000000'.$i]);
        }
    }

    public function test_the_leads_index_runs_a_fixed_number_of_queries(): void
    {
        $this->seedLeads(3);
        $few = $this->queriesFor('/leads?reset=1');

        $this->seedLeads(20);
        $many = $this->queriesFor('/leads?reset=1');

        $this->assertSame($few, $many, 'a full page of leads costs no more queries than three');
        $this->assertLessThanOrEqual(self::LEADS_INDEX_MAX, $many);
    }

    public function test_the_dashboard_runs_a_fixed_number_of_queries(): void
    {
        $this->seedLeads(3);
        $few = $this->queriesFor('/dashboard?reset=1');

        $this->seedLeads(20);
        $many = $this->queriesFor('/dashboard?reset=1');

        $this->assertSame($few, $many, 'more follow-ups in the panels cost no more queries');
        $this->assertLessThanOrEqual(self::DASHBOARD_MAX, $many);
    }

    public function test_the_to_do_and_soft_delete_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('todos', ['status', 'scheduled_at']));
        $this->assertTrue(Schema::hasIndex('leads', ['deleted_at']));
    }

    /* ---------------- helpers ---------------- */

    private function queriesFor(string $url): int
    {
        // warm up anything resolved once per process (config, taxonomy)
        $this->actingAs($this->admin)->get($url)->assertOk();

        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });

        $this->actingAs($this->admin)->get($url)->assertOk();

        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $count;
    }

    /**
     * Leads on every project, owner and partner, each with a completed call, a
     * pending one (overdue, today or later) and a stage history.
     */
    private function seedLeads(int $count): void
    {
        $stages = ['fresh', 'in_discussion', 'site_visit_done', 'booking_done', 'lost'];

        for ($i = 0; $i < $count; $i++) {
            $owner = $this->staff[$i % count($this->staff)];

            $lead = Lead::create([
                'first_name' => 'Lead'.$i, 'last_name' => 'Test',
                'mobile_number' => (string) fake()->unique()->numberBetween(9000000000, 9999999999),
                'project_id' => $this->projects[$i % 2]->id, 'source' => $i % 2 ? 'broker' : 'walk_in',
                'channel_partner_id' => $i % 2 ? $this->partners[$i % 4 > 1 ? 1 : 0]->id : null,
                'stage' => $stages[$i % count($stages)], 'stage_changed_at' => now()->subDays($i % 5),
                'assigned_to' => $owner->id, 'created_by' => $this->admin->id,
            ]);

            Todo::create([
                'lead_id' => $lead->id, 'assigned_to' => $owner->id, 'created_by' => $this->admin->id,
                'scheduled_at' => now()->subDays(2), 'type' => 'call', 'status' => 'completed',
                'outcome_stage' => $lead->stage, 'completed_at' => now()->subDay(), 'completed_by' => $owner->id,
            ]);

            Todo::create([
                'lead_id' => $lead->id, 'assigned_to' => $owner->id, 'created_by' => $this->admin->id,
                'scheduled_at' => now()->addHours(($i % 3 - 1) * 30), 'type' => 'call', 'status' => 'pending',
            ]);
        }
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
}
