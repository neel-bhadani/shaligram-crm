<?php

namespace Tests\Feature;

use App\Jobs\ProcessMetaLead;
use App\Jobs\ProcessWhatsAppLead;
use App\Models\Alert;
use App\Models\Integration;
use App\Models\IntegrationEvent;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadEnquiry;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A number that is already a lead, arriving again from Facebook or WhatsApp:
 * recorded, its owner alerted, a lost lead reopened as fresh, and listed on
 * the dashboard's Repeat enquiries panel until somebody follows it up.
 */
class RepeatEnquiryTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE = '9820012345';

    private User $admin;

    private User $tia;

    private User $tom;

    private User $sam;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-18 10:18', 'Asia/Kolkata'));
        config(['integrations.providers.whatsapp.tag_routing' => false]);

        $this->admin = $this->user('admin', 'Ann');
        $this->tia = $this->user('telecaller', 'Tia');
        $this->tom = $this->user('telecaller', 'Tom');
        $this->sam = $this->user('salesperson', 'Sam');
        $this->project = Project::create(['name' => 'Vanam']);
        $this->project->salespeople()->attach($this->sam->id);

        foreach (['facebook', 'whatsapp'] as $provider) {
            $integration = Integration::forProvider($provider);
            $integration->mergeSettings([
                'api_key' => 'eleven-za-api-key-0123456789',
                'page_access_token' => 'token',
                'app_secret' => 'secret',
                'page_id' => '1029',
                'default_project_id' => $this->project->id,
                'assign_to_user_id' => $this->tia->id,
            ]);
            $integration->is_active = true;
            $integration->save();
        }
    }

    public function test_a_facebook_repeat_on_a_lost_lead_reopens_it_as_fresh(): void
    {
        $lead = $this->lead('lost', $this->sam, ['reason' => 'budget', 'not_connected_count' => 2]);

        $this->facebook('lead-2');

        $this->assertReopened($lead, 'facebook', 'Facebook');
    }

    public function test_a_whatsapp_repeat_on_a_lost_lead_reopens_it_as_fresh(): void
    {
        $lead = $this->lead('lost', $this->sam, ['reason' => 'budget', 'not_connected_count' => 2]);

        $this->whatsApp();

        $this->assertReopened($lead, 'whatsapp', 'WhatsApp');
    }

    public function test_a_repeat_on_an_open_or_booked_lead_changes_nothing_but_is_recorded(): void
    {
        foreach (['site_visit_done', 'booking_done'] as $i => $stage) {
            $lead = $this->lead($stage, $this->sam, ['mobile_number' => "981111111{$i}"]);
            $todo = $stage === 'booking_done' ? null : $this->pendingTodo($lead);

            $this->facebook("lead-{$stage}", "981111111{$i}");

            $lead->refresh();
            $this->assertSame($stage, $lead->stage);
            $this->assertSame($this->sam->id, $lead->assigned_to);
            $this->assertSame($todo ? [$todo->id] : [], Todo::where('lead_id', $lead->id)->where('status', 'pending')->pluck('id')->all());
            $this->assertSame(0, Todo::where('lead_id', $lead->id)->where('status', 'completed')->count(), 'no stage change written');

            $enquiry = LeadEnquiry::where('lead_id', $lead->id)->sole();
            $this->assertFalse($enquiry->reopened);
            $this->assertSame('facebook', $enquiry->source);

            $alert = Alert::where('lead_id', $lead->id)->sole();
            $this->assertSame($this->sam->id, $alert->user_id);
            $this->assertSame("{$lead->full_name} enquired again via Facebook", $alert->title);
        }

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.total', 2)
            ->where('repeatEnquiries.rows.0.reopened', false)
            ->where('repeatEnquiries.rows.0.todo', null)
            ->where('repeatEnquiries.rows.1.todo.id', fn ($id) => $id !== null));
    }

    public function test_a_repeat_on_an_open_lead_with_no_follow_up_books_a_call_for_its_owner(): void
    {
        $lead = $this->lead('site_visit_done', $this->sam);

        $this->facebook('lead-2');

        $todo = Todo::where('lead_id', $lead->id)->where('status', 'pending')->sole();
        $this->assertSame('call', $todo->type);
        $this->assertSame($this->sam->id, $todo->assigned_to);
        $this->assertTrue($todo->scheduled_at->equalTo(now()));
        $this->assertSame('Enquired again via Facebook', $todo->remarks);
        $this->assertNull($todo->created_by);

        $lead->refresh();
        $this->assertSame('site_visit_done', $lead->stage);
        $this->assertSame($this->sam->id, $lead->assigned_to);
        $this->assertSame($this->sam->id, Alert::where('lead_id', $lead->id)->sole()->user_id);

        // the row's Update completes this follow-up
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.rows.0.todo.id', $todo->id));
    }

    public function test_a_repeat_on_a_lead_with_a_follow_up_leaves_it_alone(): void
    {
        $lead = $this->lead('site_visit_done', $this->sam);
        $todo = $this->pendingTodo($lead);
        $due = $todo->scheduled_at->toDateTimeString();

        $this->facebook('lead-2');

        $this->assertSame([$todo->id], Todo::where('lead_id', $lead->id)->where('status', 'pending')->pluck('id')->all());
        $this->assertSame($due, $todo->refresh()->scheduled_at->toDateTimeString());
        $this->assertSame(0, Todo::where('lead_id', $lead->id)->where('status', '!=', 'pending')->count());
    }

    public function test_two_repeats_before_handling_book_one_follow_up(): void
    {
        $lead = $this->lead('connected', $this->tia);

        $this->facebook('lead-2');
        Carbon::setTestNow(now()->addMinutes(5));
        $this->whatsApp();

        $this->assertSame(1, Todo::where('lead_id', $lead->id)->where('status', 'pending')->count());
        $this->assertSame(2, LeadEnquiry::where('lead_id', $lead->id)->count());
    }

    public function test_a_repeat_on_a_lead_nobody_active_holds_books_the_call_for_its_new_owner(): void
    {
        $lead = $this->lead('connected', $this->tom);
        $this->tom->update(['is_active' => false]);

        $this->whatsApp();

        // assigned as a new lead at this stage would be: the telecaller desk
        $lead->refresh();
        $this->assertSame($this->tia->id, $lead->assigned_to);

        $todo = Todo::where('lead_id', $lead->id)->where('status', 'pending')->sole();
        $this->assertSame($this->tia->id, $todo->assigned_to);
        $this->assertSame('call', $todo->type);
        $this->assertSame('Enquired again via WhatsApp', $todo->remarks);
        $this->assertSame([$this->tia->id], Alert::where('lead_id', $lead->id)->pluck('user_id')->all());
    }

    public function test_a_booked_lead_gets_no_follow_up(): void
    {
        $lead = $this->lead('booking_done', $this->sam);

        $this->facebook('lead-2');

        $this->assertSame(0, Todo::where('lead_id', $lead->id)->count());
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.rows.0.id', $lead->id)
            ->where('repeatEnquiries.rows.0.todo', null));
    }

    public function test_the_timeline_shows_each_enquiry_in_time_order(): void
    {
        $lead = $this->lead('lost', $this->sam);

        $this->facebook('lead-2');
        Carbon::setTestNow(now()->addMinutes(5));
        $this->whatsApp();

        $timeline = $this->actingAs($this->admin)->getJson(route('leads.show', $lead))->assertOk()->json('timeline');
        $titles = array_column($timeline, 'title');

        $first = array_search('Enquired again', $titles, true);
        $this->assertNotFalse($first);
        $this->assertSame('Stage changed', $titles[$first + 1], 'the reopen follows its enquiry');
        $this->assertSame('Enquired again', $titles[$first + 2]);
        $this->assertSame($titles, array_column(collect($timeline)->sortBy('at')->values()->all(), 'title'));

        $details = collect($timeline[$first]['details'])->pluck('value', 'label');
        $this->assertSame('Facebook', $details['Source']);
        $this->assertSame('Vanam', $details['Project']);
        $this->assertSame('18 Dec 2026, 10:18 AM', $details['Enquired']);
        $this->assertSame('enquired_again', $timeline[$first]['kind']);

        $this->assertSame('WhatsApp', collect($timeline[$first + 2]['details'])->pluck('value', 'label')['Source']);
    }

    public function test_a_repeat_on_a_lead_nobody_active_holds_alerts_the_admins(): void
    {
        $this->sam->update(['is_active' => false]);
        $lead = $this->lead('site_visit_done', $this->sam);
        $this->pendingTodo($lead);

        $this->whatsApp();

        $this->assertSame([$this->admin->id], Alert::where('lead_id', $lead->id)->pluck('user_id')->all());
    }

    public function test_a_redelivery_records_nothing(): void
    {
        $this->facebook('lead-1');
        $lead = Lead::sole();

        $this->facebook('lead-1');

        $this->assertSame('duplicate', IntegrationEvent::latest('id')->first()->result);
        $this->assertSame(0, LeadEnquiry::count());
        $this->assertSame(0, LeadActivity::where('action', LeadActivity::EnquiredAgain)->count());
        $this->assertSame('fresh', $lead->refresh()->stage);
    }

    public function test_a_repeat_on_a_deleted_lead_is_only_logged(): void
    {
        $lead = $this->lead('lost', $this->sam);
        $lead->delete();

        $this->facebook('lead-2');

        $this->assertSame('lost', Lead::withTrashed()->find($lead->id)->stage);
        $this->assertSame(0, LeadEnquiry::count());
        $this->assertSame(0, Alert::count());

        $event = IntegrationEvent::sole();
        $this->assertSame('repeat_enquiry', $event->result);
        $this->assertNull($event->lead_id);

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.total', 0));
    }

    public function test_repeats_group_until_the_stage_changes_and_show_again_after(): void
    {
        $lead = $this->lead('site_visit_done', $this->sam);
        $todo = $this->pendingTodo($lead);

        $this->facebook('lead-2');
        Carbon::setTestNow(now()->addMinutes(5));
        $this->whatsApp();

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.total', 1)
            ->has('repeatEnquiries.rows', 1)
            ->where('repeatEnquiries.rows.0.id', $lead->id)
            ->where('repeatEnquiries.rows.0.times', 2)
            ->where('repeatEnquiries.rows.0.source', 'whatsapp'));

        // an Update that leaves the stage where it is keeps the label
        Carbon::setTestNow(now()->addMinutes(5));
        $this->actingAs($this->sam)->post(route('todos.complete', $todo), [
            'stage' => 'site_visit_done',
            'remarks' => 'Spoke to them about the enquiry.',
            'follow_up_at' => now()->addDay()->format('Y-m-d H:i'),
            'follow_up_type' => 'call',
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, LeadEnquiry::open()->count());
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.rows.0.times', 2));

        // moving the stage clears it
        $this->actingAs($this->sam)->post(route('todos.complete', $lead->pendingTodo), [
            'stage' => 'connected',
            'remarks' => 'Back to square one.',
            'follow_up_at' => now()->addDay()->format('Y-m-d H:i'),
            'follow_up_type' => 'call',
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, LeadEnquiry::open()->count());
        $this->assertSame($this->sam->id, LeadEnquiry::first()->handled_by);
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.total', 0));

        Carbon::setTestNow(now()->addMinutes(5));
        $this->facebook('lead-3');

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.total', 1)
            ->where('repeatEnquiries.rows.0.times', 1));
    }

    public function test_a_booked_lead_is_marked_handled_by_hand(): void
    {
        $lead = $this->lead('booking_done', $this->sam);
        $this->facebook('lead-2');

        $this->actingAs($this->tom)->post(route('leads.enquiries.handled', $lead))->assertForbidden();
        $this->actingAs($this->sam)->post(route('leads.enquiries.handled', $lead))->assertRedirect();

        $this->assertSame(0, LeadEnquiry::open()->count());
    }

    public function test_a_telecaller_sees_only_their_own_leads_and_an_admin_sees_all(): void
    {
        $tias = $this->lead('connected', $this->tia, ['mobile_number' => '9811111111']);
        $toms = $this->lead('connected', $this->tom, ['mobile_number' => '9822222222']);
        $this->pendingTodo($tias);
        $this->pendingTodo($toms);

        $this->facebook('lead-a', '9811111111');
        $this->facebook('lead-b', '9822222222');

        $this->actingAs($this->tia)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.total', 1)
            ->where('repeatEnquiries.rows.0.id', $tias->id));

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.total', 2));
    }

    private function assertReopened(Lead $lead, string $source, string $label): void
    {
        $lead->refresh();

        $this->assertSame('fresh', $lead->stage);
        $this->assertSame(0, $lead->not_connected_count);
        $this->assertNull($lead->reason);
        $this->assertTrue($lead->stage_changed_at->equalTo(now()));
        $this->assertSame('telecaller', $lead->owner->role);
        $this->assertSame('telecaller', $lead->assigned_role);

        $todo = $lead->pendingTodo;
        $this->assertNotNull($todo);
        $this->assertSame('call', $todo->type);
        $this->assertSame($lead->assigned_to, $todo->assigned_to);
        $this->assertTrue($todo->scheduled_at->equalTo(now()));
        $this->assertSame(1, Todo::where('lead_id', $lead->id)->where('status', 'pending')->count());

        // the stage change, written the normal way, as the system
        $change = Todo::where('lead_id', $lead->id)->where('status', 'completed')->sole();
        $this->assertSame('fresh', $change->outcome_stage);
        $this->assertSame("Reopened: enquired again via {$label}", $change->remarks);
        $this->assertNull($change->completed_by);

        $actions = LeadActivity::where('lead_id', $lead->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame([LeadActivity::EnquiredAgain, LeadActivity::StageChanged], array_values(array_diff($actions, LeadActivity::CHILDREN)));
        $enquiry = LeadEnquiry::sole();
        $this->assertSame((string) $enquiry->id, LeadActivity::where('action', LeadActivity::EnquiredAgain)->sole()->to_value);

        $this->assertSame($lead->id, $enquiry->lead_id);
        $this->assertSame($source, $enquiry->source);
        $this->assertTrue($enquiry->reopened);
        $this->assertNull($enquiry->handled_at);

        $alert = Alert::sole();
        $this->assertSame($lead->assigned_to, $alert->user_id);
        $this->assertSame("{$lead->full_name} enquired again — reopened as Fresh", $alert->title);

        $event = IntegrationEvent::sole();
        $this->assertSame('repeat_enquiry', $event->result);
        $this->assertSame($lead->id, $event->lead_id);
        // linked, so enquiries:backfill never records it a second time
        $this->assertSame($event->id, $enquiry->refresh()->integration_event_id);

        $this->assertSame(0, Lead::count() - 1, 'no second lead');

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('repeatEnquiries.total', 1)
            ->where('repeatEnquiries.rows.0.id', $lead->id)
            ->where('repeatEnquiries.rows.0.reopened', true)
            ->where('repeatEnquiries.rows.0.source', $source)
            ->where('repeatEnquiries.rows.0.source_label', $label)
            ->where('repeatEnquiries.rows.0.times', 1)
            ->where('repeatEnquiries.rows.0.todo.id', $todo->id));

        $this->actingAs($this->admin)->get('/integrations')->assertInertia(fn (Assert $page) => $page
            ->where('events.0.lead_url', fn ($url) => str_contains($url, self::MOBILE)));
    }

    private function facebook(string $leadgenId, string $mobile = self::MOBILE): void
    {
        dispatch_sync(new ProcessMetaLead('facebook', $leadgenId, [
            ['name' => 'full_name', 'values' => ['Asha Mehta']],
            ['name' => 'phone_number', 'values' => [$mobile]],
        ]));
    }

    private function whatsApp(): void
    {
        dispatch_sync(new ProcessWhatsAppLead('insert', [
            'name' => 'Asha Mehta',
            'mobileNo' => '91'.self::MOBILE,
            'updatedAt' => now()->toIso8601String(),
        ]));
    }

    private function lead(string $stage, User $owner, array $attributes = []): Lead
    {
        return Lead::create($attributes + [
            'first_name' => 'Asha',
            'last_name' => 'Mehta',
            'mobile_number' => self::MOBILE,
            'project_id' => $this->project->id,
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
