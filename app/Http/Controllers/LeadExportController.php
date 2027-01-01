<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Support\Csv;
use App\Support\Download;
use App\Support\Format;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Leads → CSV. The file holds the leads the screen shows: the tab, search,
 * owner and period chosen there, and only the leads this login may see.
 * Same format as the students export: UTF-8 with BOM, CRLF line endings.
 */
class LeadExportController extends Controller
{
    public function export(Request $request): StreamedResponse
    {
        $user = $request->user();
        $tab = (string) $request->query('tab', 'unread');
        abort_unless(Lead::tabLabel($tab) !== null, 404);
        $seeAll = $user->can('leads.all');

        $leads = Lead::filteredFor($user, (string) $request->query('owner', ''), (string) $request->query('period', ''))
            ->inTab($tab)
            ->search((string) $request->query('q', ''))
            ->with(['assignee:id,name', 'contacter:id,name', 'commenter:id,name'])
            ->latest()
            ->get();

        $filename = 'BBT Leads - '.Lead::tabLabel($tab).'.csv';

        return Download::named(response()->streamDownload(function () use ($leads, $seeAll) {
            echo Csv::BOM;
            echo Csv::row(array_merge(
                ['Name', 'Phone', 'Email', 'Interested in', 'Source', 'Received', 'Stage'],
                $seeAll ? ['Assigned to', 'Assigned at'] : [],
                ['Contacted by', 'Contacted at', 'Time to contact', 'Comment', 'Comment by', 'Notes'],
            ));

            foreach ($leads as $lead) {
                echo Csv::row(array_merge(
                    [
                        $lead->name, $lead->phone, $lead->email, $lead->course_interest,
                        ucfirst((string) $lead->source), Format::dateTime($lead->created_at), $lead->stageLabel(),
                    ],
                    $seeAll ? [
                        $lead->assignee?->name ?? '',
                        $lead->assigned_at ? Format::dateTime($lead->assigned_at) : '',
                    ] : [],
                    [
                        $lead->contacter?->name ?? '',
                        $lead->contacted_at ? Format::dateTime($lead->contacted_at) : '',
                        Format::gap($lead->assigned_at, $lead->contacted_at),
                        $lead->comment, $lead->commenter?->name ?? '', $lead->notes,
                    ],
                ));
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']), $filename);
    }
}
