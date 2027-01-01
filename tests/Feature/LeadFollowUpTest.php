<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Services\LeadRotation;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/** The Follow up now list, and new leads shared by how many each person won. */
class LeadFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private User $sana;

    private User $ali;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        User::query()->update(['is_active' => false, 'receives_leads' => false]);
        $allDay = ['role_id' => 'officer', 'receives_leads' => true, 'shift_start' => '00:00', 'shift_end' => '00:00'];
        $this->sana = User::factory()->create(['name' => 'Sana'] + $allDay);
        $this->ali = User::factory()->create(['name' => 'Ali'] + $allDay);
        $this->admin = User::factory()->create(['name' => 'Boss', 'role_id' => 'admin']);
    }

    private function lead(string $name, string $stage, ?User $to = null): Lead
    {
        return Lead::create(['name' => $name, 'phone' => '03001234567', 'stage' => $stage, 'stage_changed_at' => now(), 'assigned_to' => ($to ?? $this->sana)->id]);
    }

    private function due(): array
    {
        return Lead::inTab('due')->orderBy('id')->pluck('name')->all();
    }

    public function test_a_follow_up_lead_left_quiet_is_due_until_followed_up(): void
    {
        $outline = $this->lead('Outline', 'outline_shared');
        $this->lead('Ineligible', 'not_eligible');
        $this->lead('Winner', 'won');
        $this->assertSame([], $this->due());

        $this->travel(3)->days();
        $this->travel(1)->minutes();
        $this->assertSame(['Outline'], $this->due());

        Volt::actingAs($this->sana)->test('pages.leads')
            ->assertViewHas('dueCount', 1)
            ->call('setTab', 'due')
            ->assertSee('Outline')
            ->assertSee(rawurlencode('I am following up'), false)
            ->call('whatsappOpened', $outline->id)
            ->assertViewHas('dueCount', 0);

        $this->assertSame('outline_shared', $outline->fresh()->stage);
        $this->travel(4)->days();
        $this->assertSame(['Outline'], $this->due());
        Volt::actingAs($this->sana)->test('pages.leads')->call('followedUp', $outline->id);
        $this->assertSame([], $this->due());
    }

    public function test_news_brings_back_follow_up_and_not_eligible_leads_once(): void
    {
        $this->lead('Outline', 'outline_shared');
        $ineligible = $this->lead('Ineligible', 'not_eligible');
        $this->lead('Refused', 'not_interested');
        $this->lead('Winner', 'won');
        $this->travel(1)->hours();

        Volt::actingAs($this->admin)->test('pages.leads')
            ->call('openNews')
            ->call('announceNews')->assertHasErrors('newsText')
            ->set('newsText', 'New batch, {name}')
            ->call('announceNews')
            ->assertSet('tab', 'due')
            ->assertSee(rawurlencode('New batch, Ineligible'), false);

        $this->assertSame(['Outline', 'Ineligible'], $this->due());

        // Moved to Not eligible after the news: they were spoken to since.
        $this->travel(1)->hours();
        $this->lead('Later', 'not_eligible');
        Volt::actingAs($this->sana)->test('pages.leads')->call('whatsappOpened', $ineligible->id);
        $this->assertSame(['Outline'], $this->due());

        // Told the news, a not eligible lead stays off the list however long passes.
        $this->travel(30)->days();
        $this->assertSame(['Outline'], $this->due());

        Volt::actingAs($this->admin)->test('pages.leads')->call('openNews')->call('stopNews');
        $this->assertNull(Setting::current()->lead_news_at);
    }

    public function test_staff_cannot_announce_or_follow_up_somebody_elses_lead(): void
    {
        $theirs = $this->lead('Theirs', 'outline_shared', $this->ali);
        $this->travel(4)->days();

        Volt::actingAs($this->sana)->test('pages.leads')->assertDontSee('Announce news')
            ->assertViewHas('dueCount', 0)
            ->set('newsText', 'x')->call('announceNews')->assertForbidden();

        $this->expectException(ModelNotFoundException::class);
        Volt::actingAs($this->sana)->test('pages.leads')->call('followedUp', $theirs->id);
    }

    public function test_the_follow_up_list_can_be_exported(): void
    {
        $this->lead('Outline', 'outline_shared');
        $this->travel(4)->days();

        $csv = $this->actingAs($this->admin)->get('/leads/export?tab=due')->assertOk()->streamedContent();
        $this->assertStringContainsString('Outline', $csv);
    }

    /** How many of the next $n leads each person gets. */
    private function hand(int $n): array
    {
        $got = [];
        for ($i = 0; $i < $n; $i++) {
            $name = app(LeadRotation::class)->next()->name;
            $got[$name] = ($got[$name] ?? 0) + 1;
        }
        ksort($got);

        return $got;
    }

    public function test_whoever_wins_more_gets_more_new_leads(): void
    {
        $zara = User::factory()->create(['name' => 'Zara', 'role_id' => 'officer', 'receives_leads' => true, 'shift_start' => '00:00', 'shift_end' => '00:00']);
        foreach (range(1, 4) as $i) {
            $this->lead("S{$i}", 'won');
        }
        $this->lead('A1', 'won', $this->ali);
        $this->lead('A2', 'won', $this->ali);

        // Shares of 30, 20 and 10.
        $this->assertSame(['Ali' => 20, 'Sana' => 30, 'Zara' => 10], $this->hand(60));

        // Somebody going off shift leaves the rest sharing by the same rule.
        $zara->update(['is_active' => false]);
        $this->assertSame(['Ali' => 20, 'Sana' => 30], $this->hand(50));
    }

    public function test_equal_or_old_wins_give_equal_turns(): void
    {
        $this->lead('Old', 'won');
        $this->travel(91)->days();
        $this->assertSame(['Ali' => 5, 'Sana' => 5], $this->hand(10));

        $this->lead('S', 'won');
        $this->lead('A', 'won', $this->ali);
        $this->assertSame(['Ali' => 5, 'Sana' => 5], $this->hand(10));
    }
}
