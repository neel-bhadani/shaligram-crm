<?php

namespace Tests\Feature;

use App\Jobs\ProcessMetaLead;
use App\Models\AutomationRule;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadEnquiry;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use App\Services\LeadFollowUpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * "Repeat enquiry" as a sub-stage label: shown beside the real stage while an
 * enquiry is open, filterable on the Leads page, and cleared only when the
 * stage moves (or by hand) — never by a follow-up that leaves the stage alone.
 */
class RepeatEnquirySubstageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tia;

    private User $tom;

    private User $sam;

    private Project $vanam;

    private Project $aranya;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-18 10:18', 'Asia/Kolkata'));

        $this->admin = $this->user('admin', 'Ann');
        $this->tia = $this->user('telecaller', 'Tia');
        $this->tom = $this->user('telecaller', 'Tom');
        $this->sam = $this->user('salesperson', 'Sam');
        $this->vanam = Project::create(['name' => 'Vanam']);
        $this->aranya = Project::create(['name' => 'Aranya']);
        $this->vanam->salespeople()->attach($this->sam->id);
        $this->aranya->salespeople()->attach($this->sam->id);
    }

    public function test_the_label_rides_on_the_leads_list_the_lead_view_and_the_follow_ups_page(): void
    {
        $lead = $this->lead('connected', $this->tia);
        $quiet = $this->lead('connected', $this->tia, ['mobile_number' => '9820000002']);
        $this->pendingTodo($lead);
        $this->pendingTodo($quiet);
        $this->enquiry($lead, 'facebook', now()->subDay());
        $this->enquiry($lead, 'whatsapp', now()->subHour());

        $label = ['source' => 'WhatsApp', 'enquired_at' => now()->subHour()->toIso8601String(), 'times' => 2];

        $this->actingAs($this->tia)->get('/leads')->assertInertia(fn (Assert $page) => $page
            ->where('leads.data', fn ($rows) => collect($rows)->firstWhere('id', $lead->id)['repeat_enquiry'] === $label
                && collect($rows)->firstWhere('id', $quiet->id)['repeat_enquiry'] === null
                && ! array_key_exists('open_enquiries', collect($rows)->firstWhere('id', $lead->id))));

        $this->actingAs($this->tia)->getJson("/leads/{$lead->id}")
            ->assertOk()
            ->assertJsonPath('lead.repeat_enquiry', $label);

        $this->actingAs($this->tia)->get('/todos?reset=1&tab=upcoming')->assertInertia(fn (Assert $page) => $page
            ->where('todos.data', fn ($rows) => collect($rows)->firstWhere('lead_id', $lead->id)['lead']['repeat_enquiry'] === $label
                && collect($rows)->firstWhere('lead_id', $quiet->id)['lead']['repeat_enquiry'] === null));
    }

    public function test_the_label_rides_on_the_dashboard_panels(): void
    {
        $lead = $this->lead('connected', $this->tia);
        $this->pendingTodo($lead)->update(['scheduled_at' => now()->addHour()]);
        $this->enquiry($lead, 'facebook', now()->subHour());

        $label = ['source' => 'Facebook', 'enquired_at' => now()->subHour()->toIso8601String(), 'times' => 1];

        $this->actingAs($this->tia)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.rows.0.lead.repeat_enquiry', $label)
            ->where('followUps.today.rows.0.lead.repeat_enquiry', $label));
    }

    public function test_a_follow_up_without_a_stage_change_keeps_it_and_a_stage_change_clears_it(): void
    {
        $lead = $this->lead('connected', $this->tia);
        $todo = $this->pendingTodo($lead);
        $this->enquiry($lead, 'facebook', now()->subHour());

        $this->actingAs($this->tia)->post(route('todos.complete', $todo), [
            'stage' => 'connected',
            'remarks' => 'Called back, same place.',
            'follow_up_at' => now()->addDay()->format('Y-m-d H:i'),
            'follow_up_type' => 'call',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, LeadEnquiry::open()->count(), 'a call logged on the same stage leaves the label');

        $this->actingAs($this->tia)->put("/leads/{$lead->id}", $this->editPayload($lead->fresh(), [
            'stage' => 'not_connected',
            'follow_up_at' => now()->addDay()->format('Y-m-d H:i'),
            'follow_up_type' => 'call',
        ]))->assertSessionHasNoErrors();

        $enquiry = LeadEnquiry::sole();
        $this->assertNotNull($enquiry->handled_at);
        $this->assertSame($this->tia->id, $enquiry->handled_by);
    }

    public function test_an_edit_that_keeps_the_stage_keeps_the_label(): void
    {
        $lead = $this->lead('connected', $this->tia);
        $this->pendingTodo($lead);
        $this->enquiry($lead, 'facebook', now()->subHour());

        $this->actingAs($this->admin)->put("/leads/{$lead->id}", $this->editPayload($lead, ['email' => 'asha@example.test']))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, LeadEnquiry::open()->count());
    }

    public function test_a_reassignment_onto_a_new_stage_clears_it_for_the_admin_who_did_it(): void
    {
        $lead = $this->lead('connected', $this->tia);
        $this->pendingTodo($lead);
        $this->enquiry($lead, 'facebook', now()->subHour());

        $this->actingAs($this->admin)
            ->put(route('leads.reassign', $lead), ['assigned_to' => $this->tom->id, 'stage' => 'not_connected'])
            ->assertSessionHasNoErrors();

        $this->assertSame('not_connected', $lead->fresh()->stage);
        $this->assertSame($this->admin->id, LeadEnquiry::sole()->handled_by);
    }

    public function test_a_stage_moved_by_an_automation_clears_it(): void
    {
        AutomationRule::create([
            'name' => 'Assigned means connected',
            'trigger' => 'lead_assigned',
            'conditions' => [],
            'actions' => [['type' => 'change_stage', 'stage' => 'not_connected']],
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $lead = $this->lead('connected', $this->tia);
        $this->pendingTodo($lead);
        $this->enquiry($lead, 'facebook', now()->subHour());

        $this->actingAs($this->admin);
        app(LeadFollowUpService::class)->assign($lead, $this->tom);

        $this->assertSame('not_connected', $lead->fresh()->stage);
        $enquiry = LeadEnquiry::sole();
        $this->assertNotNull($enquiry->handled_at);
        $this->assertNull($enquiry->handled_by, 'the automation, not a person, moved it');
    }

    public function test_reopening_a_lost_lead_as_fresh_leaves_the_label_on(): void
    {
        foreach (['facebook', 'whatsapp'] as $provider) {
            $integration = Integration::forProvider($provider);
            $integration->mergeSettings([
                'page_access_token' => 'token',
                'app_secret' => 'secret',
                'page_id' => '1029',
                'default_project_id' => $this->vanam->id,
                'assign_to_user_id' => $this->tia->id,
            ]);
            $integration->is_active = true;
            $integration->save();
        }

        $lead = $this->lead('lost', $this->sam, ['reason' => 'budget']);

        dispatch_sync(new ProcessMetaLead('facebook', 'lead-2', [
            ['name' => 'full_name', 'values' => ['Asha Mehta']],
            ['name' => 'phone_number', 'values' => [$lead->mobile_number]],
        ]));

        $this->assertSame('fresh', $lead->fresh()->stage);
        $enquiry = LeadEnquiry::sole();
        $this->assertTrue($enquiry->reopened);
        $this->assertNull($enquiry->handled_at);
    }

    public function test_mark_done_clears_it_without_moving_the_stage(): void
    {
        $lead = $this->lead('booking_done', $this->sam);
        $this->enquiry($lead, 'facebook', now()->subHour());

        $this->actingAs($this->sam)->postJson(route('leads.enquiries.handled', $lead))->assertNoContent();

        $this->assertSame('booking_done', $lead->fresh()->stage);
        $this->assertSame($this->sam->id, LeadEnquiry::sole()->handled_by);
        $this->assertNull($lead->fresh()->load('openEnquiries')->repeat_enquiry);
    }

    public function test_mark_done_is_refused_on_a_lead_the_user_cannot_see(): void
    {
        $lead = $this->lead('connected', $this->tia);
        $this->enquiry($lead, 'facebook', now()->subHour());

        $this->actingAs($this->tom)->postJson(route('leads.enquiries.handled', $lead))->assertForbidden();

        $this->assertSame(1, LeadEnquiry::open()->count());
    }

    public function test_the_chip_counts_and_filters_with_the_other_filters_and_the_users_visibility(): void
    {
        // Tia: two repeats on Vanam (one connected, one not_connected), one on Aranya, one quiet
        $a = $this->lead('connected', $this->tia, ['mobile_number' => '9820000011']);
        $b = $this->lead('not_connected', $this->tia, ['mobile_number' => '9820000012']);
        $c = $this->lead('connected', $this->tia, ['mobile_number' => '9820000013', 'project_id' => $this->aranya->id]);
        $this->lead('connected', $this->tia, ['mobile_number' => '9820000014']);
        // Tom: one repeat, and one whose enquiry is already handled
        $d = $this->lead('connected', $this->tom, ['mobile_number' => '9820000015']);
        $e = $this->lead('connected', $this->tom, ['mobile_number' => '9820000016']);

        foreach ([$a, $b, $c, $d] as $lead) {
            $this->enquiry($lead, 'facebook', now()->subHour());
        }
        $this->enquiry($a, 'whatsapp', now()->subMinutes(5));
        $this->enquiry($e, 'facebook', now()->subHour(), ['handled_at' => now(), 'handled_by' => $this->tom->id]);

        $ids = fn (Assert $page, array $expected) => $page->where('leads.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect($expected)->pluck('id')->sort()->values()->all());

        // admin, no filter: 4 leads, not 5 enquiries
        $this->actingAs($this->admin)->get('/leads?reset=1')->assertInertia(fn (Assert $page) => $page->where('repeatCount', 4));
        $this->actingAs($this->admin)->get('/leads?reset=1&repeat=1')->assertInertia(fn (Assert $page) => $ids($page->where('repeatCount', 4)->where('filters.repeat', '1'), [$a, $b, $c, $d]));

        // with a project, an owner, and a stage-chip count that does not move
        $this->actingAs($this->admin)->get("/leads?reset=1&repeat=1&project_id={$this->vanam->id}")
            ->assertInertia(fn (Assert $page) => $ids($page->where('repeatCount', 3), [$a, $b, $d]));
        $this->actingAs($this->admin)->get("/leads?reset=1&repeat=1&project_id={$this->vanam->id}&assigned_to={$this->tia->id}")
            ->assertInertia(fn (Assert $page) => $ids($page->where('repeatCount', 2)->where('stageCounts.total', 3), [$a, $b]));

        // a telecaller counts and sees only their own
        $this->actingAs($this->tia)->get('/leads?reset=1&repeat=1')
            ->assertInertia(fn (Assert $page) => $ids($page->where('repeatCount', 3), [$a, $b, $c]));
        $this->actingAs($this->tom)->get('/leads?reset=1&repeat=1')
            ->assertInertia(fn (Assert $page) => $ids($page->where('repeatCount', 1), [$d]));

        // combined with a stage
        $this->actingAs($this->admin)->get('/leads?reset=1&repeat=1&stage=connected')
            ->assertInertia(fn (Assert $page) => $ids($page, [$a, $c, $d]));
    }

    private function enquiry(Lead $lead, string $source, Carbon $at, array $attributes = []): LeadEnquiry
    {
        return LeadEnquiry::create($attributes + [
            'lead_id' => $lead->id,
            'source' => $source,
            'project_id' => $lead->project_id,
            'enquired_at' => $at,
            'reopened' => false,
        ]);
    }

    private function lead(string $stage, User $owner, array $attributes = []): Lead
    {
        return Lead::create($attributes + [
            'first_name' => 'Asha',
            'last_name' => 'Mehta',
            'mobile_number' => '9820000001',
            'project_id' => $this->vanam->id,
            'source' => 'facebook',
            'stage' => $stage,
            'assigned_to' => $owner->id,
            'assigned_role' => $owner->role,
            'stage_changed_at' => now()->subWeek(),
            'last_activity_at' => now()->subWeek(),
        ]);
    }

    private function pendingTodo(Lead $lead): Todo
    {
        return Todo::create([
            'lead_id' => $lead->id,
            'assigned_to' => $lead->assigned_to,
            'scheduled_at' => now()->addDay(),
            'type' => 'call',
            'status' => 'pending',
        ]);
    }

    private function editPayload(Lead $lead, array $overrides = []): array
    {
        return array_merge([
            'first_name' => $lead->first_name,
            'middle_name' => $lead->middle_name,
            'last_name' => $lead->last_name,
            'mobile_number' => $lead->mobile_number,
            'email' => $lead->email,
            'project_id' => $lead->project_id,
            'source' => $lead->source,
            'stage' => $lead->stage,
        ], $overrides);
    }

    private function user(string $role, string $first): User
    {
        return User::create([
            'first_name' => $first,
            'last_name' => 'User',
            'email' => fake()->unique()->safeEmail(),
            'mobile_number' => (string) fake()->unique()->numberBetween(9000000000, 9999999999),
            'role' => $role,
            'is_active' => true,
            'password' => 'password',
        ]);
    }
}
