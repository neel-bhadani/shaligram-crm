<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadEnquiry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LeadEnquiryController extends Controller
{
    /**
     * Close a lead's open repeat enquiries by hand.
     *
     * Logging a follow-up closes them on its own — see
     * LeadFollowUpService::complete(). This is for the lead with no follow-up
     * to log: a booked lead has none, and its Repeat enquiries row would
     * otherwise stay on the dashboard for good.
     */
    public function handled(Request $request, Lead $lead): RedirectResponse
    {
        $this->authorize('view', $lead);

        LeadEnquiry::markHandled($lead->id, $request->user()->id);

        return back()->with('success', 'Repeat enquiry marked as handled.');
    }
}
