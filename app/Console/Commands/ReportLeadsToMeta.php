<?php

namespace App\Console\Commands;

use App\Models\Lead;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Tell Meta how its leads turned out: Won or Closed.
 *
 * Meta's Conversions API for CRM leads takes an event per lead, keyed by the
 * lead id Meta gave the form submission, and uses it to find more people like
 * the ones who enrolled. The event names below are what you map to funnel
 * stages in Events Manager (Dataset > Settings > Conversion leads).
 *
 * It runs on the schedule rather than when somebody changes the stage, so a
 * slow or refusing Meta never holds up the Leads screen, and a refused event
 * is simply tried again on the next run. Only leads that came from a Meta
 * form (a numeric Meta lead id) are reported; Meta ignores events older than
 * seven days, so stage changes older than that are left alone.
 */
class ReportLeadsToMeta extends Command
{
    protected $signature = 'leads:report-meta';

    protected $description = 'Send Won and Closed leads back to Meta as CRM conversion events';

    /** Stage => the event name Meta receives. */
    public const EVENTS = [
        'won' => 'Won',
        'closed' => 'Closed',
    ];

    public function handle(): int
    {
        $dataset = (string) config('services.meta.dataset_id');
        $token = (string) (config('services.meta.capi_token') ?: config('services.meta.token'));

        if ($dataset === '' || $token === '') {
            $this->error('META_DATASET_ID and META_LEADS_TOKEN (or META_CAPI_TOKEN) must be set in .env.');

            return self::FAILURE;
        }

        $leads = Lead::query()
            ->whereIn('stage', array_keys(self::EVENTS))
            ->whereNotNull('external_id')
            ->where('stage_changed_at', '>=', now()->subDays(7))
            ->where(fn ($q) => $q->whereNull('meta_reported_stage')->orWhereColumn('meta_reported_stage', '!=', 'stage'))
            ->orderBy('id')
            ->get()
            ->filter(fn (Lead $lead) => self::metaLeadId($lead) !== null);

        $sent = $failed = 0;
        foreach ($leads as $lead) {
            $error = $this->send($dataset, $token, $lead);

            if ($error === null) {
                $lead->forceFill([
                    'meta_reported_stage' => $lead->stage,
                    'meta_reported_at' => now(),
                    'meta_report_error' => null,
                ])->saveQuietly();
                $sent++;
            } else {
                $lead->forceFill(['meta_report_error' => mb_substr($error, 0, 255)])->saveQuietly();
                $failed++;
            }
        }

        $this->info("Meta outcomes: {$sent} sent, {$failed} refused.");

        return $failed > 0 && $sent === 0 ? self::FAILURE : self::SUCCESS;
    }

    /** The lead id Meta knows the lead by, or null for a lead not from Meta. */
    public static function metaLeadId(Lead $lead): ?string
    {
        $id = trim((string) $lead->external_id);

        return preg_match('/^\d{10,20}$/', $id) ? $id : null;
    }

    /** Null when Meta accepted the event, else why not. */
    private function send(string $dataset, string $token, Lead $lead): ?string
    {
        $event = [
            'event_name' => self::EVENTS[$lead->stage],
            'event_time' => $lead->stage_changed_at->getTimestamp(),
            'action_source' => 'system_generated',
            'user_data' => ['lead_id' => (int) self::metaLeadId($lead)],
            'custom_data' => [
                'event_source' => 'crm',
                'lead_event_source' => (string) config('services.meta.crm_name'),
            ],
        ];

        try {
            // The token goes in the header so it never lands in a logged URL.
            $response = Http::baseUrl('https://graph.facebook.com/'.config('services.meta.graph_version'))
                ->withToken($token)
                ->acceptJson()
                ->timeout(20)
                ->post("$dataset/events", ['data' => [$event]]);
        } catch (Throwable $e) {
            return 'Could not reach Meta: '.$e->getMessage();
        }

        if ($response->successful() && $response->json('events_received') >= 1) {
            return null;
        }

        return $response->json('error.error_user_msg')
            ?? $response->json('error.message')
            ?? 'Meta answered HTTP '.$response->status().'.';
    }
}
