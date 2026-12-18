<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadEnquiry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LeadEnquiryController extends Controller
{
    /**
     * "Mark done": clear a lead's "Repeat enquiry" label by hand.
     *
     * Moving the stage clears it on its own — see
     * LeadFollowUpService::applyStage(). This is for the lead that will not
     * move: a booked lead, say. Anyone who can see the lead may.
     */
    public function handled(Request $request, Lead $lead): RedirectResponse|Response
    {
        $this->authorize('view', $lead);

        LeadEnquiry::markHandled($lead->id, $request->user()->id);

        // the lead view calls this with axios and reloads itself
        return $request->wantsJson()
            ? response()->noContent()
            : back()->with('success', 'Repeat enquiry marked as done.');
    }
}
