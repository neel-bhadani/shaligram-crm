<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Integration;
use App\Models\IntegrationEvent;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadEnquiry;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use App\Services\LeadTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * `enquiries:backfill`: repeat enquiries logged on the Integrations page
 * before they were recorded, turned into lead_enquiries rows and history.
 */
class RepeatEnquiryBackfillTest extends TestCase
{
    use RefreshDatabase;

    private User $tia;

    private User $sam;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-18 12:00', 'Asia/Kolkata'));

        $this->user('admin', 'Ann');
        $this->tia = $this->user('telecaller', 'Tia');
        $this->sam = $this->user('salesperson', 'Sam');
        $this->project = Project::create(['name' => 'Vanam']);
        $this->project->salespeople()->attach($this->sam->id);

        foreach (['facebook', 'whatsapp'] as $provider) {
            $integration = Integration::forProvider($provider);
            $integration->mergeSettings([
                'default_project_id' => $this->project->id,
                'assign_to_user_id' => $this->tia->id,
            ]);
            $integration->save();
        }
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $lead = $this->lead('lost');
        $this->event($lead, '2026-12-10 10:00');

        $this->artisan('enquiries:backfill', ['--reopen-lost' => true])
            ->expectsOutputToContain('Matched to a lead: 1')
            ->expectsOutputToContain('Dry run: nothing was changed')
            ->assertSuccessful();

        $this->assertSame(0, LeadEnquiry::count());
        $this->assertSame(0, LeadActivity::count());
        $this->assertSame('lost', $lead->refresh()->stage);
        $this->assertSame(0, Alert::count());
    }

    public function test_events_before_from_are_ignored(): void
    {
        $lead = $this->lead('connected');
        $this->event($lead, '2026-11-30 23:59');
        $kept = $this->event($lead, '2026-12-01 00:00');

        $this->artisan('enquiries:backfill', ['--apply' => true])->assertSuccessful();

        $this->assertSame([$kept->id], LeadEnquiry::pluck('integration_event_id')->all());

        $this->artisan('enquiries:backfill', ['--apply' => true, '--from' => '2026-11-01'])->assertSuccessful();
        $this->assertSame(2, LeadEnquiry::count());
    }

    public function test_the_lead_is_found_from_lead_id_or_from_the_message(): void
    {
        $byId = $this->lead('connected', '9811111111');
        $byText = $this->lead('connected', '9822222222');

        $this->event($byId, '2026-12-10 10:00', source: 'whatsapp', formName: 'Vanam ad');
        $event = $this->event($byText, '2026-12-11 16:01', linked: false);

        $this->artisan('enquiries:backfill', ['--apply' => true])->assertSuccessful();

        $first = LeadEnquiry::where('lead_id', $byId->id)->sole();
        $this->assertSame('whatsapp', $first->source);
        $this->assertSame($this->project->id, $first->project_id);
        $this->assertSame('Vanam ad', $first->form_name);
        $this->assertSame('2026-12-10 10:00:00', $first->enquired_at->toDateTimeString());

        $second = LeadEnquiry::where('lead_id', $byText->id)->sole();
        $this->assertSame($event->id, $second->integration_event_id);
        $this->assertSame('facebook', $second->source);

        // the history line, dated when they enquired
        $activity = LeadActivity::where('lead_id', $byText->id)->sole();
        $this->assertSame(LeadActivity::EnquiredAgain, $activity->action);
        $this->assertSame((string) $second->id, $activity->to_value);
        $this->assertSame('2026-12-11 16:01:00', $activity->created_at->toDateTimeString());

        $entry = collect(app(LeadTimeline::class)->for($byText))->firstWhere('kind', 'enquired_again');
        $this->assertSame('Enquired again', $entry['title']);
        $this->assertSame('11 Dec 2026, 4:01 PM', $entry['at_exact']);
    }

    public function test_a_deleted_or_missing_lead_is_skipped(): void
    {
        $deleted = $this->lead('connected');
        $this->event($deleted, '2026-12-10 10:00');
        $deleted->delete();

        IntegrationEvent::create([
            'provider' => 'facebook', 'result' => 'repeat_enquiry', 'external_id' => 'x',
            'message' => 'This number is already lead #99999 on this project — a repeat enquiry, not a new lead.',
            'created_at' => '2026-12-10 11:00',
        ]);
        IntegrationEvent::create([
            'provider' => 'facebook', 'result' => 'repeat_enquiry', 'external_id' => 'y',
            'message' => 'Something with no lead in it.', 'created_at' => '2026-12-10 12:00',
        ]);

        $this->artisan('enquiries:backfill', ['--apply' => true])
            ->expectsOutputToContain('Skipped, lead deleted: 1')
            ->expectsOutputToContain('Skipped, lead does not exist: 1')
            ->expectsOutputToContain('Skipped, no lead in the event: 1')
            ->assertSuccessful();

        $this->assertSame(0, LeadEnquiry::count());
    }

    public function test_a_rerun_creates_no_duplicates(): void
    {
        $lead = $this->lead('connected');
        $this->event($lead, '2026-12-10 10:00');

        $this->artisan('enquiries:backfill', ['--apply' => true])->assertSuccessful();
        $this->artisan('enquiries:backfill', ['--apply' => true])
            ->expectsOutputToContain('Skipped, already recorded: 1')
            ->assertSuccessful();

        $this->assertSame(1, LeadEnquiry::count());
        $this->assertSame(1, LeadActivity::count());
    }

    public function test_an_enquiry_recorded_live_is_not_recorded_again(): void
    {
        $lead = $this->lead('connected');
        $event = $this->event($lead, '2026-12-10 10:00');
        LeadEnquiry::create(['lead_id' => $lead->id, 'source' => 'facebook', 'enquired_at' => $event->created_at]);

        $this->artisan('enquiries:backfill', ['--apply' => true])->assertSuccessful();

        $this->assertSame(1, LeadEnquiry::count());
    }

    public function test_a_later_follow_up_marks_it_handled(): void
    {
        $answered = $this->lead('connected', '9811111111');
        $waiting = $this->lead('connected', '9822222222');
        $this->event($answered, '2026-12-10 10:00');
        $this->event($waiting, '2026-12-10 10:00');

        // before the enquiry: not an answer to it
        $this->completedTodo($answered, '2026-12-09 10:00');
        $this->completedTodo($waiting, '2026-12-09 10:00');
        $this->completedTodo($answered, '2026-12-10 15:30');

        $this->artisan('enquiries:backfill', ['--apply' => true])->assertSuccessful();

        $this->assertSame('2026-12-10 15:30:00', LeadEnquiry::where('lead_id', $answered->id)->sole()->handled_at->toDateTimeString());
        $this->assertSame($this->tia->id, LeadEnquiry::where('lead_id', $answered->id)->sole()->handled_by);
        $this->assertNull(LeadEnquiry::where('lead_id', $waiting->id)->sole()->handled_at);
        $this->assertSame([$waiting->id], LeadEnquiry::open()->pluck('lead_id')->all());
    }

    public function test_reopen_lost_reopens_only_still_lost_unanswered_leads(): void
    {
        $unanswered = $this->lead('lost', '9811111111');
        $answered = $this->lead('lost', '9822222222');
        $moved = $this->lead('connected', '9833333333');
        $this->event($unanswered, '2026-12-10 10:00');
        $this->event($answered, '2026-12-10 10:00');
        $this->event($moved, '2026-12-10 10:00');
        $this->completedTodo($answered, '2026-12-11 10:00');

        $this->artisan('enquiries:backfill', ['--apply' => true, '--reopen-lost' => true])->assertSuccessful();

        $unanswered->refresh();
        $this->assertSame('fresh', $unanswered->stage);
        $this->assertSame($this->tia->id, $unanswered->assigned_to);
        $todo = Todo::where('lead_id', $unanswered->id)->where('status', 'pending')->sole();
        $this->assertSame('call', $todo->type);
        $this->assertTrue($todo->scheduled_at->equalTo(now()));
        $this->assertTrue(LeadEnquiry::where('lead_id', $unanswered->id)->sole()->reopened);
        $this->assertSame([$this->tia->id], Alert::where('lead_id', $unanswered->id)->pluck('user_id')->all());

        $this->assertSame('lost', $answered->refresh()->stage);
        $this->assertSame('connected', $moved->refresh()->stage);

        // no follow-ups or alerts for anyone else
        $this->assertSame(0, Todo::whereIn('lead_id', [$answered->id, $moved->id])->where('status', 'pending')->count());
        $this->assertSame(1, Alert::count());
    }

    public function test_without_reopen_lost_nothing_is_reopened(): void
    {
        $lead = $this->lead('lost');
        $this->event($lead, '2026-12-10 10:00');

        $this->artisan('enquiries:backfill', ['--apply' => true])
            ->expectsOutputToContain('Still Lost: 1')
            ->expectsOutputToContain('not reopened (no --reopen-lost)')
            ->assertSuccessful();

        $this->assertSame('lost', $lead->refresh()->stage);
        $this->assertFalse(LeadEnquiry::sole()->reopened);
        $this->assertSame(0, Todo::where('status', 'pending')->count());
        $this->assertSame(0, Alert::count());
    }

    private function event(Lead $lead, string $at, string $source = 'facebook', ?string $formName = null, bool $linked = true): IntegrationEvent
    {
        return IntegrationEvent::create([
            'provider' => $source,
            'result' => 'repeat_enquiry',
            'external_id' => uniqid('ext-'),
            'lead_id' => $linked ? $lead->id : null,
            'form_name' => $formName,
            'message' => "This number is already lead #{$lead->id} on this project — a repeat enquiry, not a new lead.",
            'created_at' => $at,
        ]);
    }

    private function lead(string $stage, string $mobile = '9820012345'): Lead
    {
        $owner = $stage === 'connected' || $stage === 'lost' ? $this->sam : $this->tia;

        return Lead::create([
            'first_name' => 'Asha',
            'last_name' => 'Mehta',
            'mobile_number' => $mobile,
            'project_id' => $this->project->id,
            'source' => 'facebook',
            'stage' => $stage,
            'assigned_to' => $owner->id,
            'assigned_role' => $owner->role,
            'reason' => $stage === 'lost' ? 'budget' : null,
        ]);
    }

    private function completedTodo(Lead $lead, string $at): Todo
    {
        return Todo::create([
            'lead_id' => $lead->id,
            'assigned_to' => $lead->assigned_to,
            'scheduled_at' => $at,
            'type' => 'call',
            'status' => 'completed',
            'outcome_stage' => $lead->stage,
            'completed_at' => $at,
            'completed_by' => $this->tia->id,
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
