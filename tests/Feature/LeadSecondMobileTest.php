<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The optional second mobile number on a lead. Never required, open to
 * telecallers, and outside every duplicate rule.
 */
class LeadSecondMobileTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $telecaller;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 11:00'));

        $this->admin = $this->user('admin', 'Ann');
        $this->telecaller = $this->user('telecaller', 'Tia');
        $this->project = Project::create(['name' => 'Alpha']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_lead_can_be_created_with_a_second_number(): void
    {
        $lead = $this->createLead(['alternate_mobile_number' => '9123456789']);

        $this->assertSame('9123456789', $lead->alternate_mobile_number);
    }

    public function test_a_lead_can_be_created_without_a_second_number(): void
    {
        $lead = $this->createLead([]);

        $this->assertNull($lead->alternate_mobile_number);
    }

    public function test_an_empty_second_number_is_stored_as_null(): void
    {
        $lead = $this->createLead(['alternate_mobile_number' => '']);

        $this->assertNull(DB::table('leads')->where('id', $lead->id)->value('alternate_mobile_number'));
    }

    #[DataProvider('invalidNumbers')]
    public function test_a_malformed_second_number_is_refused(string $number): void
    {
        $this->actingAs($this->admin)
            ->postJson('/leads', $this->payload(['alternate_mobile_number' => $number]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['alternate_mobile_number' => 'Enter a 10 digit mobile number.']);

        $this->assertSame(0, Lead::count());
    }

    /** @return array<string, array{0: string}> */
    public static function invalidNumbers(): array
    {
        return [
            'nine digits' => ['912345678'],
            'letters' => ['91234abcde'],
        ];
    }

    public function test_a_second_number_equal_to_the_main_number_is_refused(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/leads', $this->payload(['alternate_mobile_number' => '9876543210']))
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'alternate_mobile_number' => 'The second number must be different from the main mobile number.',
            ]);
    }

    public function test_an_edit_adds_changes_and_clears_the_second_number(): void
    {
        $lead = $this->createLead([]);

        $this->edit($lead, $this->admin, ['alternate_mobile_number' => '9123456789']);
        $this->assertSame('9123456789', $lead->fresh()->alternate_mobile_number);

        $this->edit($lead, $this->admin, ['alternate_mobile_number' => '9000000001']);
        $this->assertSame('9000000001', $lead->fresh()->alternate_mobile_number);

        $this->edit($lead, $this->admin, ['alternate_mobile_number' => '']);
        $this->assertNull($lead->fresh()->alternate_mobile_number);
    }

    public function test_a_telecaller_can_edit_the_second_number_on_their_own_lead(): void
    {
        $this->assertFalse($this->telecaller->can_('edit_leads'));
        $lead = $this->createLead([]);
        $this->assertSame($this->telecaller->id, $lead->assigned_to);

        $this->edit($lead, $this->telecaller, ['alternate_mobile_number' => '9123456789']);

        $this->assertSame('9123456789', $lead->fresh()->alternate_mobile_number);
    }

    public function test_searching_the_leads_list_by_the_second_number_finds_the_lead(): void
    {
        $lead = $this->createLead(['alternate_mobile_number' => '9123456789']);

        $this->actingAs($this->admin)->get('/leads?search=91234 56789')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Leads/Index')
                ->has('leads.data', 1)
                ->where('leads.data.0.id', $lead->id)
                ->where('leads.data.0.alternate_mobile_number', '9123456789'));
    }

    public function test_a_change_to_the_second_number_is_on_the_timeline(): void
    {
        $lead = $this->createLead(['alternate_mobile_number' => '9123456789']);

        $this->edit($lead, $this->admin, ['alternate_mobile_number' => '9000000001']);

        $this->assertSame(
            [['field' => 'Second mobile number', 'from' => '9123456789', 'to' => '9000000001']],
            $this->timelineChanges($lead),
        );
    }

    public function test_saving_the_same_second_number_adds_nothing_to_the_timeline(): void
    {
        $lead = $this->createLead(['alternate_mobile_number' => '9123456789']);

        $this->edit($lead, $this->admin, ['alternate_mobile_number' => '9123456789']);

        $this->assertSame([], $this->timelineChanges($lead));
    }

    public function test_the_view_popup_data_includes_the_second_number(): void
    {
        $lead = $this->createLead(['alternate_mobile_number' => '9123456789']);

        $this->actingAs($this->admin)->getJson("/leads/{$lead->id}")->assertOk()
            ->assertJsonPath('lead.alternate_mobile_number', '9123456789');
    }

    public function test_the_leads_export_has_a_second_mobile_number_column_next_to_mobile(): void
    {
        $this->createLead(['alternate_mobile_number' => '9123456789']);

        $csv = $this->actingAs($this->admin)->post('/export-data/download', [
            'data_type' => 'leads', 'format' => 'csv', 'from' => null, 'to' => null,
        ], ['Accept' => 'application/json'])->assertOk()->streamedContent();

        $lines = array_values(array_filter(explode("\n", trim($csv)), fn ($line) => trim($line) !== ''));
        $header = str_getcsv(ltrim($lines[0], "\u{FEFF}"));
        $position = array_search('Mobile Number', $header, true);

        $this->assertNotFalse($position);
        $this->assertSame('Second mobile number', $header[$position + 1]);
        $this->assertStringContainsString('9123456789', $csv);
    }

    public function test_a_lead_whose_main_number_is_another_leads_second_number_is_created_normally(): void
    {
        $this->createLead(['alternate_mobile_number' => '9123456789']);

        $this->actingAs($this->admin)
            ->postJson('/leads', $this->payload(['mobile_number' => '9123456789', 'first_name' => 'Ravi']))
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('warning');

        $this->assertSame(2, Lead::count());
    }

    /* ---------------- fixtures ---------------- */

    /** @return list<array{field: string, from: ?string, to: ?string}> */
    private function timelineChanges(Lead $lead): array
    {
        return collect($this->actingAs($this->admin)->getJson("/leads/{$lead->id}")->assertOk()->json('timeline'))
            ->pluck('change')->filter()->values()->all();
    }

    /** @param  array<string, mixed>  $fields */
    private function createLead(array $fields): Lead
    {
        $this->actingAs($this->admin)
            ->postJson('/leads', $this->payload($fields))
            ->assertRedirect()->assertSessionHasNoErrors();

        return Lead::latest('id')->first();
    }

    /** @param  array<string, mixed>  $fields */
    private function edit(Lead $lead, User $by, array $fields): void
    {
        $lead->refresh();

        $this->actingAs($by)
            ->putJson("/leads/{$lead->id}", $fields + $lead->only([
                'first_name', 'middle_name', 'last_name', 'mobile_number', 'email', 'project_id', 'source', 'stage',
            ]))
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function payload(array $fields): array
    {
        return $fields + [
            'first_name' => 'Meera',
            'last_name' => 'Sharma',
            'mobile_number' => '9876543210',
            'project_id' => $this->project->id,
            'source' => 'walk_in',
            'stage' => 'fresh',
            'follow_up_type' => 'call',
            'follow_up_at' => now()->addDay()->format('Y-m-d H:i'),
            'submission_key' => (string) fake()->uuid(),
        ];
    }

    private function user(string $role, string $first): User
    {
        return User::create([
            'first_name' => $first,
            'last_name' => 'Tester',
            'email' => strtolower($first).'@example.test',
            'mobile_number' => (string) fake()->unique()->numberBetween(9000000000, 9999999999),
            'role' => $role,
            'is_active' => true,
            'password' => 'password',
        ]);
    }
}
