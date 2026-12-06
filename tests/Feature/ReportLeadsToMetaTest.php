<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportLeadsToMetaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.meta.dataset_id' => 'DATASET',
            'services.meta.token' => 'system-token',
            'services.meta.crm_name' => 'BBT POS',
        ]);
        Http::preventStrayRequests();
    }

    private function lead(array $attrs = []): Lead
    {
        return Lead::forceCreate($attrs + [
            'name' => 'Ayesha', 'source' => 'facebook', 'external_id' => '1234567890123456',
            'stage' => 'won', 'stage_changed_at' => now()->subHour(),
        ]);
    }

    public function test_it_is_refused_without_a_dataset(): void
    {
        config(['services.meta.dataset_id' => null]);

        $this->artisan('leads:report-meta')->assertFailed();
    }

    public function test_a_won_lead_is_sent_once(): void
    {
        Http::fake(['graph.facebook.com/*/DATASET/events' => Http::response(['events_received' => 1])]);
        $lead = $this->lead();

        $this->artisan('leads:report-meta')->assertSuccessful();
        $this->artisan('leads:report-meta')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            $event = $r['data'][0];

            return $r->hasHeader('Authorization', 'Bearer system-token')
                && $event['event_name'] === 'Won'
                && $event['action_source'] === 'system_generated'
                && $event['user_data']['lead_id'] === 1234567890123456
                && $event['custom_data'] === ['event_source' => 'crm', 'lead_event_source' => 'BBT POS'];
        });
        $this->assertSame('won', $lead->fresh()->meta_reported_stage);
        $this->assertNotNull($lead->fresh()->meta_reported_at);
    }

    public function test_moving_from_won_to_closed_reports_again(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $lead = $this->lead(['meta_reported_stage' => 'won']);
        $lead->update(['stage' => 'closed', 'stage_changed_at' => now()]);

        $this->artisan('leads:report-meta')->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r['data'][0]['event_name'] === 'Closed');
        $this->assertSame('closed', $lead->fresh()->meta_reported_stage);
    }

    public function test_leads_not_from_meta_open_or_stale_are_left_alone(): void
    {
        Http::fake();
        $this->lead(['external_id' => null, 'source' => 'manual']);
        $this->lead(['external_id' => 'zap-abc']);
        $this->lead(['external_id' => '1111111111111111', 'stage' => 'interested']);
        $this->lead(['external_id' => '2222222222222222', 'stage_changed_at' => now()->subDays(8)]);

        $this->artisan('leads:report-meta')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_refusal_is_kept_and_tried_again(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Invalid lead id']], 400)
            ->push(['events_received' => 1])]);
        $lead = $this->lead();

        $this->artisan('leads:report-meta')->assertFailed();
        $this->assertNull($lead->fresh()->meta_reported_stage);
        $this->assertSame('Invalid lead id', $lead->fresh()->meta_report_error);

        $this->artisan('leads:report-meta')->assertSuccessful();
        $this->assertSame('won', $lead->fresh()->meta_reported_stage);
        $this->assertNull($lead->fresh()->meta_report_error);
    }
}
