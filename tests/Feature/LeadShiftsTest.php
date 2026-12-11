<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadContactAverage;
use App\Models\SuperAdmin;
use App\Models\User;
use App\Services\LeadRotation;
use App\Support\Clock;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Volt;
use Tests\TestCase;

class LeadShiftsTest extends TestCase
{
    use RefreshDatabase;

    private User $sana;

    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        User::query()->update(['is_active' => false, 'receives_leads' => false]);

        // The standard shift, 10:00 to 20:00, every day.
        $this->sana = User::factory()->create(['name' => 'Sana', 'role_id' => 'officer', 'receives_leads' => true]);
        $this->ali = User::factory()->create(['name' => 'Ali', 'role_id' => 'officer', 'receives_leads' => true]);
    }

    /** Thursday 10 December 2026, at $time on the institute's clock. */
    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 '.$time, Clock::tz()));
    }

    private function arrive(string $name): Lead
    {
        return Lead::create(['name' => $name, 'stage' => 'unread', 'stage_changed_at' => now()] + app(LeadRotation::class)->forNewLead());
    }

    public function test_a_shift_has_hours_days_and_can_run_past_midnight(): void
    {
        $u = new User(['name' => 'X']);
        $u->forceFill(['shift_start' => '10:00', 'shift_end' => '20:00', 'shift_days' => '12345']);

        $thu = fn ($t) => Carbon::parse('2026-12-10 '.$t, Clock::tz());
        $this->assertFalse($u->onShift($thu('09:59')));
        $this->assertTrue($u->onShift($thu('10:00')));
        $this->assertTrue($u->onShift($thu('19:59')));
        $this->assertFalse($u->onShift($thu('20:00')));
        $this->assertFalse($u->onShift(Carbon::parse('2026-12-12 12:00', Clock::tz())), 'Saturday is a day off');

        // 22:00 to 06:00, Thursdays only: Thursday night and the early hours of Friday.
        $u->forceFill(['shift_start' => '22:00', 'shift_end' => '06:00', 'shift_days' => '4']);
        $this->assertTrue($u->onShift($thu('23:00')));
        $this->assertTrue($u->onShift(Carbon::parse('2026-12-11 05:00', Clock::tz())));
        $this->assertFalse($u->onShift($thu('05:00')), 'early Thursday belongs to Wednesday night');
    }

    public function test_a_lead_goes_only_to_somebody_on_shift(): void
    {
        $this->ali->forceFill(['shift_start' => '14:00', 'shift_end' => '20:00'])->save();

        $this->at('11:00');
        $this->assertSame($this->sana->id, $this->arrive('A')->assigned_to);
        $this->assertSame($this->sana->id, $this->arrive('B')->assigned_to, 'Ali is not on yet');

        $this->at('15:00');
        $this->assertSame($this->ali->id, $this->arrive('C')->assigned_to);
        $this->assertSame($this->sana->id, $this->arrive('D')->assigned_to);
    }

    public function test_a_lead_at_night_waits_and_its_wait_starts_with_the_shift(): void
    {
        $this->at('23:30');
        $lead = $this->arrive('Night owl');
        $this->assertNull($lead->assigned_to);
        $this->assertNotNull($lead->queued_at);

        // Staff cannot pick it up before it is handed out.
        Volt::actingAs($this->sana)->test('pages.leads')->assertDontSee('Night owl');

        // Nobody is on before ten, so it keeps waiting.
        $this->travelTo(Carbon::parse('2026-12-11 09:59', Clock::tz()));
        $this->artisan('leads:assign-queued')->assertSuccessful();
        $this->assertNull($lead->fresh()->assigned_to);

        $this->travelTo(Carbon::parse('2026-12-11 10:00', Clock::tz()));
        $this->artisan('leads:assign-queued')->assertSuccessful();
        $lead->refresh();
        $this->assertSame($this->sana->id, $lead->assigned_to);
        $this->assertNull($lead->queued_at);
        $this->assertEquals(now(), $lead->assigned_at);

        // Contacted five minutes into the shift: a five-minute wait, not ten and a half hours.
        $this->travel(5)->minutes();
        Volt::actingAs($this->sana)->test('pages.leads')
            ->call('move', $lead->id, 'contacted')
            ->call('setTab', 'contacted')
            ->assertSee('5 min');
    }

    public function test_a_wait_counts_only_from_the_start_of_the_contacters_shift(): void
    {
        // Handed straight to Sana at 23:00, as leads were before shifts.
        $this->at('23:00');
        $night = Lead::create(['name' => 'Night', 'stage' => 'unread', 'stage_changed_at' => now(), 'assigned_to' => $this->sana->id]);
        $early = Lead::create(['name' => 'Early', 'stage' => 'unread', 'stage_changed_at' => now(), 'assigned_to' => $this->sana->id]);

        // One answered before her shift began, one five minutes into it.
        $this->travelTo(Carbon::parse('2026-12-11 08:00', Clock::tz()));
        Volt::actingAs($this->sana)->test('pages.leads')->call('move', $early->id, 'contacted');
        $this->travelTo(Carbon::parse('2026-12-11 10:05', Clock::tz()));
        Volt::actingAs($this->sana)->test('pages.leads')->call('move', $night->id, 'contacted')
            ->call('setTab', 'contacted')
            ->assertSee('5 min')
            ->assertSee('under 1 min');

        $this->assertSame(300, $night->fresh()->waitSeconds());
        $this->assertSame(0, $early->fresh()->waitSeconds());
        $row = LeadContactAverage::where('user_id', $this->sana->id)->firstOrFail();
        $this->assertSame(2, $row->leads);
        $this->assertSame(150, $row->average_seconds);
    }

    public function test_past_averages_are_worked_out_again_from_the_start_of_each_shift(): void
    {
        $this->at('23:00');
        $lead = Lead::create(['name' => 'Night', 'stage' => 'unread', 'stage_changed_at' => now(), 'assigned_to' => $this->sana->id]);
        $this->travelTo(Carbon::parse('2026-12-11 10:05', Clock::tz()));
        $lead->update(['stage' => 'contacted', 'contacted_by' => $this->sana->id, 'contacted_at' => now()]);

        // The figure as it was stored before shifts counted: eleven hours.
        LeadContactAverage::query()->update(['total_seconds' => 39900, 'average_seconds' => 39900]);

        $migration = require database_path('migrations/2026_12_10_000003_recount_past_contact_times_from_the_start_of_each_shift.php');
        $migration->up();

        $this->assertSame(300, LeadContactAverage::where('user_id', $this->sana->id)->firstOrFail()->average_seconds);
    }

    public function test_leads_handed_over_out_of_hours_wait_for_the_next_shift(): void
    {
        $this->at('12:00');
        $lead = $this->arrive('Ayesha');
        $this->assertSame($this->sana->id, $lead->assigned_to);

        $this->at('21:00');
        $this->sana->forceFill(['receives_leads' => false])->save();
        app(LeadRotation::class)->handOver($this->sana);

        $lead->refresh();
        $this->assertNull($lead->assigned_to);
        $this->assertNotNull($lead->queued_at);
    }

    public function test_the_super_admin_sets_each_persons_shift(): void
    {
        Auth::guard('superadmin')->login(SuperAdmin::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'o@x.pk', 'password' => 'secret-pass', 'is_active' => true]));

        Volt::test('superadmin.staff')
            ->call('setShift', $this->ali->id, 'start', '14:00')
            ->call('setShift', $this->ali->id, 'end', '25:00')
            ->call('toggleShiftDay', $this->ali->id, '7');

        $this->ali->refresh();
        $this->assertSame('14:00', $this->ali->shift_start);
        $this->assertSame('20:00', $this->ali->shift_end, 'not a time, so unchanged');
        $this->assertSame('123456', $this->ali->shift_days);
        $this->assertSame('14:00–20:00 · Mon Tue Wed Thu Fri Sat', $this->ali->shiftLabel());
    }
}
