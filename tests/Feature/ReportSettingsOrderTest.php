<?php

namespace Tests\Feature;

use App\Models\ChannelPartner;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStage;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * By stage and By source list their rows in the Stages & Sources page's order,
 * zero-filled, and follow it when an admin reorders.
 */
class ReportSettingsOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Project $alpha;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-06 12:00'));

        $this->admin = User::create([
            'first_name' => 'Admin', 'last_name' => 'Test', 'email' => 'admin@example.test',
            'mobile_number' => '9000000001', 'role' => 'admin', 'is_active' => true, 'password' => 'password',
        ]);

        $this->alpha = Project::create(['name' => 'Alpha']);
    }

    public function test_by_stage_follows_a_custom_settings_order_with_every_stage_zero_filled(): void
    {
        $order = LeadStage::ordered()->pluck('id')->reverse()->values()->all();
        $this->reorder('stages', $order);

        // the busiest stage must not float to the top
        $this->lead(['stage' => LeadStage::find($order[3])->key]);
        $this->lead(['stage' => LeadStage::find($order[3])->key]);

        $rows = $this->report('stage')['rows'];

        $this->assertSame($this->settingsKeys('stages'), array_column($rows, 'key'));
        $this->assertSame(LeadStage::find($order[0])->key, $rows[0]['key']);
        $this->assertSame(0, $rows[0]['total'], 'a stage with no leads still has its row');
    }

    public function test_by_source_follows_a_custom_settings_order_with_every_source_zero_filled(): void
    {
        $order = LeadSource::ordered()->pluck('id')->all();
        // drag the last source to the top
        array_unshift($order, array_pop($order));
        $this->reorder('sources', $order);

        $this->lead(['source' => 'walk_in']);

        $rows = $this->report('source')['rows'];

        $this->assertSame($this->settingsKeys('sources'), array_column($rows, 'key'));
        $this->assertSame(LeadSource::find($order[0])->key, $rows[0]['key']);
    }

    public function test_reordering_stages_changes_the_report_order(): void
    {
        $before = array_column($this->report('stage')['rows'], 'key');

        $order = LeadStage::ordered()->pluck('id')->all();
        array_unshift($order, array_pop($order));
        $this->reorder('stages', $order);

        $after = array_column($this->report('stage')['rows'], 'key');

        $this->assertNotSame($before, $after);
        $this->assertSame(end($before), $after[0], 'the dragged stage is now first');
        $this->assertSame($this->settingsKeys('stages'), $after);
    }

    public function test_a_source_with_no_settings_row_goes_last(): void
    {
        $this->lead(['source' => 'walk_in']);
        // a value an import wrote that no settings row explains
        $this->lead(['source' => 'mystery_fair']);

        $rows = $this->report('source')['rows'];

        $this->assertSame('mystery_fair', end($rows)['key']);
        $this->assertSame([...$this->settingsKeys('sources'), 'mystery_fair'], array_column($rows, 'key'));
    }

    public function test_the_order_holds_with_the_project_filter_and_totals_are_unchanged(): void
    {
        $beta = Project::create(['name' => 'Beta']);
        $this->lead(['source' => 'broker']);
        $this->lead(['source' => 'facebook', 'project_id' => $beta->id]);

        $all = $this->report('source');
        $alpha = $this->report('source', ['project' => $this->alpha->id]);

        $this->assertSame(array_column($all['rows'], 'key'), array_column($alpha['rows'], 'key'));
        $this->assertSame(2, $all['totals']['total']);
        $this->assertSame(2, $this->report('stage')['totals']['total']);
        $this->assertSame(1, $alpha['totals']['total']);
    }

    public function test_other_groupings_are_unchanged(): void
    {
        $idle = ChannelPartner::create(['name' => 'Idle', 'type' => 'broker', 'phone' => '9000000002']);
        $busy = ChannelPartner::create(['name' => 'Busy', 'type' => 'broker', 'phone' => '9000000003']);
        $this->lead(['source' => 'broker', 'channel_partner_id' => $busy->id]);

        $projects = array_column($this->report('project')['rows'], 'key');
        $this->assertSame([(string) $this->alpha->id], $projects);

        $partners = array_column($this->report('channel_partner')['rows'], 'key');
        $this->assertSame([(string) $busy->id], $partners, 'still only partners with leads');
        $this->assertNotContains((string) $idle->id, $partners);
    }

    /** @param  list<int>  $order */
    private function reorder(string $what, array $order): void
    {
        $this->actingAs($this->admin)
            ->post("/pipeline/$what/order", ['order' => $order])
            ->assertSessionHasNoErrors();
    }

    /** @return list<string> the keys of the settings page's list, in its order */
    private function settingsKeys(string $what): array
    {
        $rows = $this->actingAs($this->admin)->get('/pipeline')->viewData('page')['props'][$what];

        return collect($rows)->where('is_active', true)->pluck('key')->values()->all();
    }

    /** @return array<string, mixed> */
    private function report(string $group, array $query = []): array
    {
        $response = $this->actingAs($this->admin)
            ->get('/reports/leads?'.http_build_query($query + ['group' => $group, 'range' => '30', 'reset' => 1]));

        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    private function lead(array $attributes = []): Lead
    {
        static $n = 0;

        $lead = Lead::create($attributes + [
            'first_name' => 'Meera', 'last_name' => 'Sharma',
            'mobile_number' => (string) (9100000000 + ++$n),
            'project_id' => $this->alpha->id, 'source' => 'walk_in',
            'stage' => 'in_discussion', 'assigned_to' => $this->admin->id,
            'created_by' => $this->admin->id,
        ]);

        $lead->forceFill(['created_at' => now()->subDay()])->save();

        return $lead;
    }
}
