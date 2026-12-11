<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadContactAverage;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

class LeadContactTimesTest extends TestCase
{
    use RefreshDatabase;

    private User $eman;

    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        User::query()->update(['is_active' => false, 'receives_leads' => false]);

        // On shift around the clock, so waits here are plain clock time;
        // LeadShiftsTest covers counting from the start of a shift.
        $allDay = ['role_id' => 'officer', 'receives_leads' => true, 'shift_start' => '00:00', 'shift_end' => '00:00'];
        $this->eman = User::factory()->create(['name' => 'Eman'] + $allDay);
        $this->ali = User::factory()->create(['name' => 'Ali Raza'] + $allDay);
    }

    /** A lead assigned to $to at $assigned (UTC), then moved to Contacted $after minutes later. */
    private function contact(User $to, string $assigned, int $after): Lead
    {
        $this->travelTo(Carbon::parse($assigned, 'UTC'));
        $lead = Lead::create(['name' => 'L'.uniqid(), 'stage' => 'unread', 'stage_changed_at' => now(), 'assigned_to' => $to->id]);

        $this->travel($after)->minutes();
        Volt::actingAs($to)->test('pages.leads')->call('move', $lead->id, 'contacted');

        return $lead;
    }

    public function test_contacting_a_lead_updates_that_days_average_straight_away(): void
    {
        $this->contact($this->eman, '2026-12-09 05:00', 10);
        $this->contact($this->eman, '2026-12-09 06:00', 50);

        $row = LeadContactAverage::where('user_id', $this->eman->id)->sole();
        $this->assertSame('2026-12-09', $row->date->format('Y-m-d'));
        $this->assertSame(2, $row->leads);
        $this->assertSame(30 * 60, $row->average_seconds);
        $this->assertSame(0, LeadContactAverage::where('user_id', $this->ali->id)->count());
    }

    public function test_a_day_is_the_institutes_day_not_utcs(): void
    {
        // 20:00 UTC on the 8th is 01:00 on the 9th in Karachi.
        $this->contact($this->eman, '2026-12-08 19:50', 10);

        $this->assertSame('2026-12-09', LeadContactAverage::sole()->date->format('Y-m-d'));
    }

    public function test_reassigning_a_lead_later_does_not_rewrite_an_earlier_day(): void
    {
        $lead = $this->contact($this->eman, '2026-12-08 05:00', 20);

        $this->travelTo(Carbon::parse('2026-12-10 05:00', 'UTC'));
        $lead->update(['assigned_to' => $this->ali->id]);
        $this->artisan('leads:record-contact-times')->assertSuccessful();

        $row = LeadContactAverage::sole();
        $this->assertSame('2026-12-08', $row->date->format('Y-m-d'));
        $this->assertSame(20 * 60, $row->average_seconds);
    }

    public function test_the_command_backfills_earlier_days(): void
    {
        $this->contact($this->eman, '2026-12-05 05:00', 5);
        LeadContactAverage::query()->delete();

        $this->travelTo(Carbon::parse('2026-12-09 05:00', 'UTC'));
        $this->artisan('leads:record-contact-times', ['--days' => 7])->assertSuccessful();

        $this->assertSame(5 * 60, LeadContactAverage::sole()->average_seconds);
    }

    public function test_staff_see_their_own_averages_and_history_but_not_anyone_elses(): void
    {
        $this->contact($this->eman, '2026-12-08 05:00', 90);
        $this->contact($this->eman, '2026-12-09 05:00', 10);
        $this->contact($this->ali, '2026-12-09 06:00', 40);

        Volt::actingAs($this->eman)->test('pages.dashboard')
            ->assertSee('Average time to contact leads')
            ->assertSee('YOUR AVERAGE TODAY')
            ->assertSee('10 min')
            ->assertSee('1 h 30 min')
            ->assertSee('08 Dec 2026')
            ->assertDontSee('Ali Raza')
            ->assertDontSee('40 min')
            ->call('showContactFor', $this->ali->id)
            ->assertForbidden();
    }

    public function test_an_admin_sees_everyones_averages_and_can_open_one_persons_history(): void
    {
        $admin = User::factory()->create(['name' => 'Boss', 'role_id' => 'admin']);
        $this->contact($this->eman, '2026-12-09 05:00', 10);
        $this->contact($this->ali, '2026-12-09 06:00', 40);

        Volt::actingAs($admin)->test('pages.dashboard')
            ->assertSee('EVERYONE')
            ->assertSee('Eman')
            ->assertSee('Ali Raza')
            ->assertSee('40 min')
            ->assertDontSee('YOUR AVERAGE TODAY')
            ->call('showContactFor', $this->ali->id)
            ->assertSee('ALI RAZA’S DAILY AVERAGES');
    }
}
