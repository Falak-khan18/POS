<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadContactAverage;
use App\Models\Role;
use App\Models\SuperAdmin;
use App\Models\User;
use App\Services\LeadRotation;
use App\Support\Format;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use Tests\TestCase;

class LeadAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $eman;

    private User $ali;

    private User $saiqa;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        // The migrations create the institute's real officer accounts; take
        // them out so the rotation is exactly the three people below.
        User::query()->update(['is_active' => false]);

        // On shift around the clock, so turns here do not depend on the hour the
        // suite runs at; LeadShiftsTest covers shifts.
        $allDay = ['role_id' => 'officer', 'receives_leads' => true, 'shift_start' => '00:00', 'shift_end' => '00:00'];
        $this->eman = User::factory()->create(['name' => 'Eman'] + $allDay);
        $this->ali = User::factory()->create(['name' => 'Ali Raza'] + $allDay);
        $this->saiqa = User::factory()->create(['name' => 'Saiqa'] + $allDay);
    }

    private function lead(string $name, ?User $to, string $stage = 'unread'): Lead
    {
        return Lead::create(['name' => $name, 'stage' => $stage, 'stage_changed_at' => now(), 'assigned_to' => $to?->id]);
    }

    public function test_new_leads_go_to_each_person_in_turn_and_round_again(): void
    {
        config(['services.leads.webhook_token' => 'secret']);

        foreach (['A', 'B', 'C', 'D'] as $name) {
            $this->postJson('/webhooks/leads', ['name' => $name], ['Authorization' => 'Bearer secret'])->assertCreated();
        }

        $this->assertSame(
            ['A' => $this->eman->id, 'B' => $this->ali->id, 'C' => $this->saiqa->id, 'D' => $this->eman->id],
            Lead::orderBy('id')->pluck('assigned_to', 'name')->all(),
        );
    }

    public function test_a_deactivated_person_is_skipped(): void
    {
        $this->ali->update(['is_active' => false]);
        $rotation = app(LeadRotation::class);

        $this->assertSame(
            [$this->eman->id, $this->saiqa->id, $this->eman->id],
            [$rotation->next()->id, $rotation->next()->id, $rotation->next()->id],
        );
    }

    public function test_an_officer_sees_and_moves_only_their_own_leads(): void
    {
        $mine = $this->lead('Mine Lead', $this->eman);
        $theirs = $this->lead('Other Lead', $this->ali);

        Volt::actingAs($this->eman)->test('pages.leads')
            ->assertSee('Mine Lead')
            ->assertDontSee('Other Lead')
            ->assertDontSee('Assigned to')
            ->call('move', $mine->id, 'contacted');

        $this->assertSame('contacted', $mine->fresh()->stage);

        $this->expectException(ModelNotFoundException::class);
        Volt::actingAs($this->eman)->test('pages.leads')->call('move', $theirs->id, 'contacted');
    }

    public function test_an_officer_cannot_hand_a_lead_on(): void
    {
        $lead = $this->lead('Mine Lead', $this->eman);

        Volt::actingAs($this->eman)->test('pages.leads')
            ->call('assign', $lead->id, (string) $this->ali->id)
            ->assertForbidden();

        $this->assertSame($this->eman->id, $lead->fresh()->assigned_to);
    }

    public function test_an_admin_sees_every_lead_and_who_contacted_it(): void
    {
        $admin = User::factory()->create(['name' => 'Boss', 'role_id' => 'admin']);
        $lead = $this->lead('Ayesha', $this->eman);
        $this->lead('Bilal', $this->ali);

        Volt::actingAs($this->eman)->test('pages.leads')->call('move', $lead->id, 'contacted');

        $this->assertSame($this->eman->id, $lead->fresh()->contacted_by);
        $this->assertNotNull($lead->fresh()->contacted_at);

        Volt::actingAs($admin)->test('pages.leads')
            ->assertSee('Bilal')
            ->call('setTab', 'contacted')
            ->assertSee('Contacted by')
            ->assertSeeInOrder(['Ayesha', 'Contacted by', 'Eman'])
            ->assertDontSee('Bilal')
            // Narrowed to one person's leads.
            ->set('owner', (string) $this->ali->id)
            ->assertDontSee('Ayesha');
    }

    public function test_a_lead_moved_on_through_contacted_is_listed_under_its_own_stage_only(): void
    {
        $called = $this->lead('Ayesha', $this->eman);
        $keen = $this->lead('Bilal', $this->eman);
        $waiting = $this->lead('Danish', $this->eman);

        $this->travelTo(now()->startOfMinute());
        Volt::actingAs($this->eman)->test('pages.leads')
            ->call('move', $called->id, 'contacted')
            ->call('move', $called->id, 'not_interested')
            ->call('move', $keen->id, 'contacted')
            ->call('move', $keen->id, 'interested');

        foreach ([$called, $keen] as $lead) {
            $lead->refresh();
            $this->assertSame($this->eman->id, $lead->contacted_by);
            $this->assertEquals(now(), $lead->contacted_at);
        }
        $this->assertNull($waiting->fresh()->contacted_at);

        // Each is listed under its own stage only.
        Volt::actingAs($this->eman)->test('pages.leads')
            ->call('setTab', 'contacted')
            ->assertDontSee('Ayesha')->assertDontSee('Bilal')->assertDontSee('Danish')
            ->assertViewHas('tabCounts', fn ($c) => $c['contacted'] === 0 && $c['not_interested'] === 1)
            ->call('setTab', 'not_interested')
            ->assertSee('Ayesha')->assertDontSee('Bilal');
    }

    public function test_a_lead_in_initial_can_only_go_to_contacted_first(): void
    {
        $lead = $this->lead('Ayesha', $this->eman);
        $page = Volt::actingAs($this->eman)->test('pages.leads');

        foreach (array_diff(array_keys(Lead::STAGES), ['unread', 'contacted']) as $stage) {
            $page->call('move', $lead->id, $stage)->assertDispatched('bbt-toast', tone: 'warn');
            $this->assertSame('unread', $lead->fresh()->stage);
            $this->assertNull($lead->fresh()->contacted_at);
        }

        // Greyed out in the picker too, until the lead has been contacted.
        $page->assertSeeHtml('<option value="won"  disabled>')
            ->call('move', $lead->id, 'contacted')
            ->call('setTab', 'contacted')
            ->assertDontSeeHtml('<option value="won"  disabled>');

        foreach (array_diff(array_keys(Lead::STAGES), ['unread', 'contacted']) as $stage) {
            $page->call('move', $lead->id, $stage);
            $this->assertSame($stage, $lead->fresh()->stage);
        }
    }

    public function test_a_lead_moved_on_from_contacted_leaves_the_contacted_tab(): void
    {
        $lead = $this->lead('Ayesha', $this->eman);

        Volt::actingAs($this->eman)->test('pages.leads')
            ->call('move', $lead->id, 'contacted')
            ->call('setTab', 'contacted')
            ->assertSee('Ayesha')
            ->assertViewHas('tabCounts', fn ($c) => $c['unread'] === 0 && $c['contacted'] === 1)
            ->call('move', $lead->id, 'interested')
            ->assertDontSee('Ayesha')
            ->assertViewHas('tabCounts', fn ($c) => $c['contacted'] === 0 && $c['interested'] === 1)
            ->call('setTab', 'interested')
            ->assertSee('Ayesha');

        $this->assertSame($this->eman->id, $lead->fresh()->contacted_by);
    }

    public function test_moving_a_lead_on_again_keeps_who_first_contacted_it_and_when(): void
    {
        $lead = $this->lead('Ayesha', $this->eman);
        $this->travelTo(now()->startOfMinute());
        Volt::actingAs($this->eman)->test('pages.leads')->call('move', $lead->id, 'contacted');
        $first = $lead->fresh()->contacted_at;

        $this->travel(2)->hours();
        $admin = User::factory()->create(['role_id' => 'admin']);
        Volt::actingAs($admin)->test('pages.leads')
            ->call('move', $lead->id, 'interested')
            ->call('move', $lead->id, 'contacted');

        $this->assertSame($this->eman->id, $lead->fresh()->contacted_by);
        $this->assertEquals($first, $lead->fresh()->contacted_at);
    }

    public function test_leads_moved_on_before_this_change_are_counted_as_contacted(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 06:00', 'UTC'));
        $never = $this->lead('Ayesha', $this->eman);
        $this->lead('Bilal', $this->ali);
        $done = $this->lead('Danish', $this->saiqa);
        $done->update(['contacted_by' => $this->ali->id, 'contacted_at' => now()->subHour()]);

        // Moved as the old code did: stage only, nothing noted.
        $this->travel(30)->minutes();
        DB::table('leads')->where('id', $never->id)->update(['stage' => 'not_interested', 'stage_changed_at' => now()]);

        (include database_path('migrations/2026_12_17_000001_count_every_lead_past_initial_as_contacted.php'))->up();

        $never->refresh();
        $this->assertSame($this->eman->id, $never->contacted_by);
        $this->assertEquals(now(), $never->contacted_at);
        $this->assertSame(1, LeadContactAverage::where('user_id', $this->eman->id)->value('leads'));
        // Still in Initial: not contacted. Already noted: left as it was.
        $this->assertNull(Lead::where('name', 'Bilal')->value('contacted_at'));
        $this->assertSame($this->ali->id, $done->fresh()->contacted_by);
    }

    public function test_an_admin_can_hand_a_lead_to_somebody_else(): void
    {
        $admin = User::factory()->create(['role_id' => 'admin']);
        $lead = $this->lead('Ayesha', $this->eman);

        Volt::actingAs($admin)->test('pages.leads')->call('assign', $lead->id, (string) $this->saiqa->id);
        $this->assertSame($this->saiqa->id, $lead->fresh()->assigned_to);

        Volt::actingAs($this->saiqa)->test('pages.leads')->assertSee('Ayesha');
        Volt::actingAs($this->eman)->test('pages.leads')->assertDontSee('Ayesha');
    }

    public function test_when_a_lead_was_assigned_is_noted_each_time_it_changes_hands(): void
    {
        $this->travelTo(now()->setTime(9, 0));
        $lead = $this->lead('Ayesha', $this->eman);
        $this->assertEquals(now(), $lead->fresh()->assigned_at);

        // Moving it along leaves the time it was assigned alone.
        $this->travelTo(now()->setTime(10, 0));
        Volt::actingAs($this->eman)->test('pages.leads')
            ->call('move', $lead->id, 'contacted')
            ->call('setTab', 'contacted')
            ->assertSee('Contacted by');
        $this->assertEquals(now()->setTime(9, 0), $lead->fresh()->assigned_at);
        $this->assertEquals(now(), $lead->fresh()->contacted_at);

        $this->travelTo(now()->setTime(11, 0));
        $admin = User::factory()->create(['role_id' => 'admin']);
        Volt::actingAs($admin)->test('pages.leads')->call('assign', $lead->id, (string) $this->saiqa->id);
        $this->assertEquals(now(), $lead->fresh()->assigned_at);

        Volt::actingAs($admin)->test('pages.leads')->call('assign', $lead->id, '');
        $this->assertNull($lead->fresh()->assigned_at);

        // Shared out in bulk, it is stamped too.
        $this->lead('Bilal', $this->ali);
        $this->ali->update(['receives_leads' => false]);
        app(LeadRotation::class)->handOver($this->ali);
        $this->assertEquals(now(), Lead::where('name', 'Bilal')->first()->assigned_at);
    }

    public function test_the_contacted_tab_shows_how_long_a_lead_waited_to_be_contacted(): void
    {
        $this->travelTo(now()->setTime(9, 0));
        $lead = $this->lead('Ayesha', $this->eman);

        $this->travelTo(now()->setTime(11, 25));
        Volt::actingAs($this->eman)->test('pages.leads')
            ->call('move', $lead->id, 'contacted')
            ->call('setTab', 'contacted')
            ->assertSee('Time to contact')
            ->assertSee('2 h 25 min')
            ->assertSeeHtml('pill-overdue')
            ->call('setTab', 'unread')
            ->assertDontSee('Time to contact');
    }

    public function test_a_gap_reads_in_the_largest_sensible_units(): void
    {
        $at = now();
        $this->assertSame('under 1 min', Format::gap($at, $at->copy()->addSeconds(30)));
        $this->assertSame('45 min', Format::gap($at, $at->copy()->addMinutes(45)));
        $this->assertSame('3 h', Format::gap($at, $at->copy()->addHours(3)));
        $this->assertSame('2 d 4 h', Format::gap($at, $at->copy()->addHours(52)->addMinutes(10)));
        $this->assertSame('', Format::gap($at, $at->copy()->subHour()));
        $this->assertSame('', Format::gap(null, $at));
    }

    public function test_a_lead_an_officer_adds_is_their_own(): void
    {
        Volt::actingAs($this->saiqa)->test('pages.leads')->set('fName', 'Walk In')->call('save');

        $this->assertSame($this->saiqa->id, Lead::firstOrFail()->assigned_to);
    }

    public function test_distribute_shares_out_the_unread_leads_nobody_has(): void
    {
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $this->lead($name, null);
        }
        $worked = $this->lead('Worked', null, 'demo');
        $kept = $this->lead('Kept', $this->saiqa);

        $this->artisan('leads:distribute', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(5, Lead::whereNull('assigned_to')->count());

        $this->artisan('leads:distribute')->assertSuccessful();

        $this->assertSame(
            ['A' => $this->eman->id, 'B' => $this->ali->id, 'C' => $this->saiqa->id, 'D' => $this->eman->id],
            Lead::whereIn('name', ['A', 'B', 'C', 'D'])->orderBy('id')->pluck('assigned_to', 'name')->all(),
        );
        $this->assertNull($worked->fresh()->assigned_to);
        $this->assertSame($this->saiqa->id, $kept->fresh()->assigned_to);
    }

    public function test_distribute_misses_no_lead_when_the_newest_were_imported_first(): void
    {
        // As the Meta backfill left them: the higher the id, the older the lead.
        $rows = [];
        for ($i = 0; $i < 1201; $i++) {
            $at = now()->subMinutes($i);
            $rows[] = ['name' => "L{$i}", 'source' => 'facebook', 'stage' => 'unread', 'stage_changed_at' => $at, 'created_at' => $at, 'updated_at' => $at];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            Lead::insert($chunk);
        }

        $this->artisan('leads:distribute')->assertSuccessful();

        $this->assertSame(0, Lead::whereNull('assigned_to')->count());
        $this->assertSame([401, 400, 400], $this->held());
        $this->assertSame($this->ali->id, app(LeadRotation::class)->peek()->id);
    }

    public function test_the_share_button_splits_every_stage_equally_on_shift_or_not(): void
    {
        $admin = User::factory()->create(['name' => 'Boss', 'role_id' => 'admin']);
        $this->ali->update(['shift_days' => '']);
        foreach (['unread', 'demo', 'won'] as $stage) {
            foreach (range(1, 3) as $n) {
                $this->lead("{$stage} {$n}", null, $stage);
            }
        }
        $kept = $this->lead('Kept', $this->saiqa);

        Volt::actingAs($admin)->test('pages.leads')
            ->call('openShare')
            ->assertSee('Share unassigned leads equally')
            ->call('shareEqually')
            ->assertSet('shareOpen', false);

        $this->assertSame([3, 3, 4], $this->held());
        $this->assertSame(1, Lead::where('assigned_to', $this->ali->id)->where('stage', 'won')->count());
        $this->assertSame($this->saiqa->id, $kept->fresh()->assigned_to);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Unassigned leads shared out']);
    }

    public function test_the_share_button_keeps_to_the_people_and_stages_picked(): void
    {
        $admin = User::factory()->create(['name' => 'Boss', 'role_id' => 'admin']);
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $this->lead($name, null);
        }
        $won = $this->lead('Won', null, 'won');

        Volt::actingAs($admin)->test('pages.leads')
            ->call('openShare')
            ->set('sharePeople', [(string) $this->eman->id, (string) $this->saiqa->id, (string) $admin->id])
            ->set('shareFinished', false)
            ->call('shareEqually');

        $this->assertSame([2, 0, 2], $this->held());
        $this->assertNull($won->fresh()->assigned_to);
    }

    public function test_an_officer_cannot_share_leads_out(): void
    {
        $this->lead('A', null);

        Volt::actingAs($this->eman)->test('pages.leads')
            ->assertDontSee('Share equally')
            ->call('shareEqually')
            ->assertForbidden();

        $this->assertSame(1, Lead::whereNull('assigned_to')->count());
    }

    /** How many leads Eman, Ali and Saiqa each hold. */
    private function held(): array
    {
        return array_map(fn (User $u) => Lead::where('assigned_to', $u->id)->count(), [$this->eman, $this->ali, $this->saiqa]);
    }

    public function test_the_super_admin_sees_every_lead_with_who_holds_and_contacted_it(): void
    {
        $lead = $this->lead('Ayesha', $this->eman, 'contacted');
        $lead->update(['contacted_by' => $this->ali->id, 'contacted_at' => now()]);

        $this->get('/superadmin/leads')->assertRedirect();

        $owner = SuperAdmin::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'o@x.pk', 'password' => 'secret-pass', 'is_active' => true]);
        Auth::guard('superadmin')->login($owner);

        $this->get('/superadmin/leads')->assertOk();

        Volt::test('superadmin.leads')
            ->call('setTab', 'contacted')
            ->assertSeeInOrder(['Ayesha', 'Eman', 'Ali Raza']);
    }

    public function test_the_super_admin_can_filter_by_a_rotation_card(): void
    {
        $this->lead('Ayesha', $this->eman, 'unread');
        $this->lead('Bilal', $this->ali, 'unread');

        Volt::test('superadmin.leads')
            ->assertSee('Next lead')
            ->call('setOwner', (string) $this->ali->id)
            ->assertSee('Bilal')
            ->assertDontSee('Ayesha')
            ->call('setOwner', (string) $this->ali->id)
            ->assertSee('Ayesha');
    }

    public function test_officers_share_the_earlier_leads_and_the_first_to_work_one_takes_it(): void
    {
        $admin = User::factory()->create(['name' => 'Boss', 'role_id' => 'admin']);
        $earlier = $this->lead('Old Lead', null);

        Volt::actingAs($this->eman)->test('pages.leads')->assertSee('Old Lead')->assertSee('Earlier lead');
        Volt::actingAs($this->ali)->test('pages.leads')->assertSee('Old Lead')
            ->set('owner', 'mine')->assertDontSee('Old Lead');

        Volt::actingAs($this->ali)->test('pages.leads')->call('move', $earlier->id, 'contacted');

        $earlier->refresh();
        $this->assertSame($this->ali->id, $earlier->assigned_to);
        $this->assertSame($this->ali->id, $earlier->contacted_by);

        Volt::actingAs($this->eman)->test('pages.leads')->call('setTab', 'contacted')->assertDontSee('Old Lead');
        Volt::actingAs($admin)->test('pages.leads')->call('setTab', 'contacted')
            ->assertSeeInOrder(['Old Lead', 'Ali Raza']);
    }

    public function test_only_the_people_switched_on_get_new_leads(): void
    {
        $this->ali->forceFill(['receives_leads' => false])->save();
        $abdullah = User::factory()->create(['name' => 'Muhammad Abdullah', 'role_id' => 'officer']);
        $rotation = app(LeadRotation::class);

        $this->assertSame([$this->eman->id, $this->saiqa->id], $rotation->members()->pluck('id')->all());

        $owner = SuperAdmin::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'o@x.pk', 'password' => 'secret-pass', 'is_active' => true]);
        Auth::guard('superadmin')->login($owner);

        Volt::test('superadmin.staff')
            ->assertSee('Gets leads')
            ->call('toggleLeads', $abdullah->id)
            ->call('toggleLeads', $this->eman->id);

        $this->assertTrue($abdullah->fresh()->receives_leads);
        $this->assertFalse($this->eman->fresh()->receives_leads);
        $this->assertSame([$this->saiqa->id, $abdullah->id], app(LeadRotation::class)->members()->pluck('id')->all());
    }

    public function test_switching_someone_off_can_share_their_open_leads_among_the_others(): void
    {
        $a = $this->lead('A', $this->ali);
        $b = $this->lead('B', $this->ali, 'contacted');
        $c = $this->lead('C', $this->ali, 'demo');
        $won = $this->lead('Won one', $this->ali, 'won');
        $mine = $this->lead('Eman own', $this->eman);

        $owner = SuperAdmin::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'o@x.pk', 'password' => 'secret-pass', 'is_active' => true]);
        Auth::guard('superadmin')->login($owner);

        // Asks first, and Cancel changes nothing.
        Volt::test('superadmin.staff')
            ->call('toggleLeads', $this->ali->id)
            ->assertSet('leadsOffId', $this->ali->id)
            ->assertSee('Share their open leads among the others')
            ->call('cancelLeadsOff');
        $this->assertTrue($this->ali->fresh()->receives_leads);

        Volt::test('superadmin.staff')
            ->call('toggleLeads', $this->ali->id)
            ->call('switchOffLeads', true);

        $this->assertFalse($this->ali->fresh()->receives_leads);
        $this->assertSame(
            ['A' => $this->eman->id, 'B' => $this->saiqa->id, 'C' => $this->eman->id],
            Lead::whereIn('id', [$a->id, $b->id, $c->id])->orderBy('id')->pluck('assigned_to', 'name')->all(),
        );
        $this->assertSame($this->ali->id, $won->fresh()->assigned_to);
        $this->assertSame($this->eman->id, $mine->fresh()->assigned_to);
    }

    public function test_switching_someone_off_can_leave_them_their_leads(): void
    {
        $a = $this->lead('A', $this->ali);

        $owner = SuperAdmin::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'o@x.pk', 'password' => 'secret-pass', 'is_active' => true]);
        Auth::guard('superadmin')->login($owner);

        Volt::test('superadmin.staff')
            ->call('toggleLeads', $this->ali->id)
            ->call('switchOffLeads', false);

        $this->assertFalse($this->ali->fresh()->receives_leads);
        $this->assertSame($this->ali->id, $a->fresh()->assigned_to);
    }

    public function test_someone_whose_role_cannot_work_leads_cannot_be_switched_on(): void
    {
        $role = Role::create(['id' => 'accounts', 'name' => 'Accounts', 'tone' => 'navy']);
        $clerk = User::factory()->create(['name' => 'Clerk', 'role_id' => $role->id]);

        $owner = SuperAdmin::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'o@x.pk', 'password' => 'secret-pass', 'is_active' => true]);
        Auth::guard('superadmin')->login($owner);

        Volt::test('superadmin.staff')->call('toggleLeads', $clerk->id);

        $this->assertFalse($clerk->fresh()->receives_leads);
    }

    public function test_staff_comment_on_a_lead_and_the_admin_sees_who_wrote_it(): void
    {
        $admin = User::factory()->create(['name' => 'Boss', 'role_id' => 'admin']);
        $lead = $this->lead('Ayesha', $this->eman);
        $other = $this->lead('Bilal', $this->ali);

        Volt::actingAs($this->eman)->test('pages.leads')
            ->assertSee('Comment')
            ->call('saveComment', $lead->id, '  Call back after 5pm  ');

        $lead->refresh();
        $this->assertSame('Call back after 5pm', $lead->comment);
        $this->assertSame($this->eman->id, $lead->commented_by);

        Volt::actingAs($admin)->test('pages.leads')->assertSeeInOrder(['Ayesha', 'Call back after 5pm', 'Eman']);

        Volt::actingAs($this->eman)->test('pages.leads')->call('saveComment', $lead->id, '');
        $this->assertNull($lead->fresh()->comment);
        $this->assertNull($lead->fresh()->commented_by);

        $this->expectException(ModelNotFoundException::class);
        Volt::actingAs($this->eman)->test('pages.leads')->call('saveComment', $other->id, 'Not mine');
    }
}
