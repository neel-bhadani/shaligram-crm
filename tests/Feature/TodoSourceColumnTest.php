<?php

namespace Tests\Feature;

use App\Http\Controllers\TodoController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ChannelPartner;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Follow-ups page's Source column: the lead's source label, the broker it
 * came through, and no query per row to get either.
 *
 * @see TodoController::withSourceLabels()
 */
class TodoSourceColumnTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'first_name' => 'Admin', 'last_name' => 'User', 'email' => 'admin@example.test',
            'mobile_number' => '9000000001', 'role' => 'admin', 'is_active' => true, 'password' => 'password',
        ]);
        $this->project = Project::create(['name' => 'Green Court']);
    }

    public function test_a_row_carries_the_leads_source_label(): void
    {
        $this->todoFor(['source' => 'facebook']);

        $lead = $this->rows()[0]['lead'];

        $this->assertSame('Facebook', $lead['source_label']);
        $this->assertNull($lead['broker_label']);
    }

    public function test_a_broker_lead_carries_the_partner_name(): void
    {
        $firm = ChannelPartner::create(['name' => 'Shreeji Realty', 'type' => 'firm', 'phone' => '9811111111']);
        $broker = ChannelPartner::create(['name' => 'Ravi Kumar', 'type' => 'broker', 'parent_id' => $firm->id, 'phone' => '9811111112']);

        $this->todoFor(['source' => 'broker', 'channel_partner_id' => $broker->id]);

        $lead = $this->rows()[0]['lead'];

        $this->assertSame('Broker', $lead['source_label']);
        $this->assertSame($broker->fresh()->display_label, $lead['broker_label']);
        $this->assertStringContainsString('Ravi Kumar', $lead['broker_label']);
    }

    public function test_an_unknown_source_gives_null(): void
    {
        $this->todoFor(['source' => 'carrier_pigeon']);

        $this->assertNull($this->rows()[0]['lead']['source_label']);
    }

    public function test_the_query_count_does_not_grow_with_the_rows(): void
    {
        $partner = ChannelPartner::create(['name' => 'Ravi Kumar', 'type' => 'broker', 'phone' => '9811111112']);

        $this->todoFor(['source' => 'broker', 'channel_partner_id' => $partner->id]);
        // the first visit loads the cached taxonomy; that is not per row
        $this->rows();
        $one = $this->countQueries();

        foreach (range(1, 5) as $i) {
            $other = ChannelPartner::create(['name' => "Broker $i", 'type' => 'broker', 'phone' => '98111111'.(20 + $i)]);
            $this->todoFor(['source' => 'broker', 'channel_partner_id' => $other->id]);
            $this->todoFor(['source' => 'facebook']);
        }

        $this->assertSame($one, $this->countQueries());
    }

    private function countQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->rows();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->actingAs($this->admin)
            ->get('/todos?tab=today&reset=1', [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            ])
            ->json('props.todos.data');
    }

    /** @param  array<string, mixed>  $lead */
    private function todoFor(array $lead): Todo
    {
        $lead = Lead::create($lead + [
            'first_name' => 'Meera',
            'last_name' => 'Sharma',
            'mobile_number' => (string) fake()->unique()->numberBetween(9100000000, 9999999999),
            'project_id' => $this->project->id,
            'stage' => 'connected',
            'assigned_to' => $this->admin->id,
            'created_by' => $this->admin->id,
        ]);

        return Todo::create([
            'lead_id' => $lead->id,
            'assigned_to' => $this->admin->id,
            'created_by' => $this->admin->id,
            'scheduled_at' => now()->setTime(18, 0),
            'type' => 'call',
            'status' => 'pending',
        ]);
    }
}
