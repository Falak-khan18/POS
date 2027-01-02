<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

class LeadsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RolePermissionSeeder::class);

        return User::factory()->create(['role_id' => 'admin']);
    }

    public function test_a_new_lead_lands_in_unread_and_can_be_moved_along(): void
    {
        $user = $this->admin();

        Volt::actingAs($user)->test('pages.leads')
            ->set('fName', 'Ayesha')->call('save')
            ->assertSee('Ayesha');

        $lead = Lead::firstOrFail();
        $this->assertSame('unread', $lead->stage);

        Volt::actingAs($user)->test('pages.leads')
            ->call('move', $lead->id, 'contacted')
            ->call('move', $lead->id, 'demo')
            ->call('setTab', 'follow_up')
            ->assertSee('Ayesha');

        $this->assertSame('demo', $lead->fresh()->stage);
    }

    public function test_leads_can_be_filtered_by_when_they_came_in(): void
    {
        $user = $this->admin();

        // 2026-12-16 10:00 in Lahore.
        $this->travelTo(Carbon::parse('2026-12-16 05:00:00', 'UTC'));

        $at = fn (string $local) => Carbon::parse($local, 'Asia/Karachi')->utc();
        foreach ([
            'Early Bird' => '2026-12-16 02:00', // still 15 Dec in UTC, but today in Lahore
            'Yasir' => '2026-12-15 18:00',
            'Week Old' => '2026-12-11 09:00',
            'Ancient' => '2025-06-01 09:00',
        ] as $name => $local) {
            Lead::create(['name' => $name])->forceFill(['created_at' => $at($local)])->save();
        }

        $page = Volt::actingAs($user)->test('pages.leads');

        $page->set('period', 'today')
            ->assertSee('Early Bird')->assertDontSee('Yasir')->assertDontSee('Week Old');

        $page->set('period', 'yesterday')
            ->assertSee('Yasir')->assertDontSee('Early Bird')->assertDontSee('Week Old');

        $page->set('period', 'week')
            ->assertSee('Early Bird')->assertSee('Yasir')->assertSee('Week Old')->assertDontSee('Ancient');

        $page->set('period', '')->assertSee('Ancient');
    }

    public function test_the_whatsapp_link_reaches_the_lead_with_the_message_typed(): void
    {
        $lead = new Lead(['name' => 'Ayesha', 'phone' => '0300-1234567', 'course_interest' => 'Graphic Design']);

        $url = $lead->whatsappUrl('Hi {name}, {officer} here about {course} at {institute}', 'BBTI', 'Sana');

        $this->assertSame('https://wa.me/923001234567?text='.rawurlencode('Hi Ayesha, Sana here about Graphic Design at BBTI'), $url);

        // On a PC, the same chat straight in WhatsApp Web.
        $this->assertSame('https://web.whatsapp.com/send?phone=923001234567&text='.rawurlencode('Hi Ayesha, Sana here about Graphic Design at BBTI'), Lead::whatsappWebUrl($url));

        // No course asked about, and no number WhatsApp could reach.
        $this->assertStringEndsWith(rawurlencode('about our courses'), (new Lead(['name' => 'A', 'phone' => '+92 300 1234567']))->whatsappUrl('about {course}', 'x'));
        $this->assertNull((new Lead(['name' => 'A', 'phone' => '0316842216']))->whatsappUrl('hi', 'x'));
        $this->assertNull((new Lead(['name' => 'A']))->whatsappUrl('hi', 'x'));
    }

    public function test_the_whatsapp_button_marks_an_unread_lead_contacted(): void
    {
        $user = $this->admin();
        $lead = Lead::create(['name' => 'Ayesha', 'phone' => '03001234567', 'source' => 'manual', 'stage' => 'unread', 'assigned_to' => $user->id]);
        $later = Lead::create(['name' => 'Bilal', 'phone' => '03001234568', 'source' => 'manual', 'stage' => 'demo', 'assigned_to' => $user->id]);

        Volt::actingAs($user)->test('pages.leads')
            ->assertSee('https://wa.me/923001234567', false)
            ->assertSee('data-web="https://web.whatsapp.com/send?phone=923001234567&amp;text=', false)
            ->call('whatsappOpened', $lead->id)
            ->call('whatsappOpened', $later->id);

        $lead->refresh();
        $this->assertSame('contacted', $lead->stage);
        $this->assertSame($user->id, $lead->contacted_by);
        $this->assertNotNull($lead->contacted_at);
        // Further along already: it stays where it is.
        $this->assertSame('demo', $later->fresh()->stage);
    }

    public function test_the_whatsapp_message_can_be_reworded_in_settings(): void
    {
        $user = $this->admin();

        Volt::actingAs($user)->test('pages.settings')
            ->assertSet('leadWhatsapp', Setting::DEFAULT_LEAD_WHATSAPP)
            ->set('leadWhatsapp', 'Hello {name}')->call('save');
        $this->assertSame('Hello {name}', Setting::current()->leadWhatsappMessage());

        // Cleared, it goes back to the standard message.
        Volt::actingAs($user)->test('pages.settings')->set('leadWhatsapp', '  ')->call('save');
        $this->assertNull(Setting::current()->lead_whatsapp_message);
        $this->assertSame(Setting::DEFAULT_LEAD_WHATSAPP, Setting::current()->leadWhatsappMessage());
    }

    public function test_the_institute_whatsapp_number_is_set_in_settings_and_shown_on_the_button(): void
    {
        $user = $this->admin();
        Lead::create(['name' => 'Ayesha', 'phone' => '03001234567', 'source' => 'manual', 'stage' => 'unread', 'assigned_to' => $user->id]);

        Volt::actingAs($user)->test('pages.settings')
            ->set('leadWhatsappNumber', '0326-8880109')->call('save')->assertHasNoErrors();
        $this->assertSame('+92 326 8880109', Setting::current()->lead_whatsapp_number);

        Volt::actingAs($user)->test('pages.settings')
            ->assertSet('leadWhatsappNumber', '0326 8880109')
            ->set('leadWhatsappNumber', '0326 888')->call('save')->assertHasErrors('leadWhatsappNumber');
        $this->assertSame('+92 326 8880109', Setting::current()->lead_whatsapp_number);

        Volt::actingAs($user)->test('pages.leads')->assertSee('from 0326 8880109');
    }

    public function test_the_page_is_closed_without_the_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Role::create(['id' => 'nobody', 'name' => 'Nobody', 'is_system' => false, 'tone' => 'navy']);
        $user = User::factory()->create(['role_id' => 'nobody']);

        $this->actingAs($user)->get('/leads')->assertForbidden();
    }

    public function test_a_lead_can_be_marked_not_answering_and_has_its_own_tab(): void
    {
        $user = $this->admin();
        $lead = Lead::create(['name' => 'Ayesha', 'source' => 'manual', 'stage' => 'unread', 'assigned_to' => $user->id]);

        Volt::actingAs($user)->test('pages.leads')
            ->call('move', $lead->id, 'contacted')
            ->call('move', $lead->id, 'not_answering')
            ->call('setTab', 'not_answering')
            ->assertSee('Ayesha')
            ->assertSee('Not answering');

        $this->assertSame('not_answering', $lead->fresh()->stage);
    }

    public function test_a_lead_with_a_fee_problem_goes_to_low_cost_and_stays_open(): void
    {
        $user = $this->admin();
        $lead = Lead::create(['name' => 'Ayesha', 'source' => 'manual', 'stage' => 'contacted', 'assigned_to' => $user->id]);

        Volt::actingAs($user)->test('pages.leads')
            ->call('move', $lead->id, 'low_cost')
            ->assertViewHas('tabCounts', fn ($c) => $c['contacted'] === 0 && $c['follow_up'] === 1)
            ->call('setTab', 'follow_up')
            ->assertSee('Ayesha')
            ->assertSee('Low cost');

        $this->assertSame('low_cost', $lead->fresh()->stage);
        $this->assertTrue(Lead::open()->whereKey($lead->id)->exists());
    }

    public function test_every_stage_is_under_exactly_one_tab(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(Lead::STAGES), array_merge(...array_column(Lead::TABS, 1)));
    }

    public function test_the_export_holds_the_leads_in_the_chosen_tab_and_search(): void
    {
        $user = $this->admin();
        Lead::create(['name' => 'Ayesha', 'phone' => '03001234567', 'source' => 'manual', 'stage' => 'contacted', 'assigned_to' => $user->id, 'comment' => 'Call back Monday']);
        Lead::create(['name' => 'Bilal', 'source' => 'manual', 'stage' => 'contacted', 'assigned_to' => $user->id]);
        Lead::create(['name' => 'Sana', 'source' => 'manual', 'stage' => 'unread', 'assigned_to' => $user->id]);

        $res = $this->actingAs($user)->get(route('leads.export', ['tab' => 'contacted']));
        $res->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringContainsString('Ayesha', $csv);
        $this->assertStringContainsString('Call back Monday', $csv);
        $this->assertStringContainsString('Bilal', $csv);
        $this->assertStringNotContainsString('Sana', $csv);

        $csv = $this->actingAs($user)->get(route('leads.export', ['tab' => 'contacted', 'q' => 'Ayes']))->streamedContent();
        $this->assertStringContainsString('Ayesha', $csv);
        $this->assertStringNotContainsString('Bilal', $csv);
    }

    public function test_staff_export_only_the_leads_they_can_see(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $role = Role::whereHas('permissions', fn ($q) => $q->where('permission_key', 'leads.manage'))
            ->whereDoesntHave('permissions', fn ($q) => $q->where('permission_key', 'leads.all'))->first();
        if (! $role) {
            $this->markTestSkipped('No seeded role manages leads without seeing everyone\'s.');
        }
        $me = User::factory()->create(['role_id' => $role->id]);
        $other = User::factory()->create(['role_id' => $role->id]);
        Lead::create(['name' => 'Mine', 'source' => 'manual', 'stage' => 'unread', 'assigned_to' => $me->id]);
        Lead::create(['name' => 'Theirs', 'source' => 'manual', 'stage' => 'unread', 'assigned_to' => $other->id]);

        $csv = $this->actingAs($me)->get(route('leads.export', ['tab' => 'unread']))->streamedContent();
        $this->assertStringContainsString('Mine', $csv);
        $this->assertStringNotContainsString('Theirs', $csv);
        $this->assertStringNotContainsString('Assigned to', $csv);
    }
}
