<?php

namespace App\Jobs;

use App\Models\Integration;
use App\Services\IncomingLeadService;
use App\Services\IntegrationLogger;
use App\Services\LeadFormRouter;
use App\Services\MetaGraphClient;
use App\Services\MetaGraphException;
use App\Services\MetaLeadNormaliser;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Everything that happens to a Facebook lead after the webhook has said 200.
 *
 * Queued, because Meta gives a webhook a few seconds and retries anything it
 * considers slow — and this does a Graph round trip, so a synchronous webhook
 * would time out under exactly the load that matters and every retry would be
 * another delivery of a lead already being imported. The endpoint answers
 * immediately and this runs after.
 *
 * This is also what the "Send test lead" button runs. Not a copy of it and not
 * a shortcut through it: the same class, the same normalising, the same
 * idempotency checks, the same lead creation, the same log line. The single
 * difference is `$fieldData` — a test supplies the answers directly because
 * Meta has no leadgen_id for a lead nobody filled in, and cannot reach a
 * laptop to be asked. Everything after that point is byte-for-byte the path a
 * real lead takes.
 */
class ProcessMetaLead implements ShouldQueue
{
    use Queueable;

    /**
     * Only a transient Graph failure is retried — see handle(). Meta redelivers
     * on any non-2xx, so the job's own retries are kept small: a Graph outage
     * is better answered by Meta's redelivery an hour later than by this job
     * sitting in the queue.
     */
    public $tries = 3;

    public $backoff = [10, 60];

    /**
     * @param  string  $provider  which card on the Integrations page this is
     * @param  string  $leadgenId  Meta's id for the enquiry, and our external_id
     * @param  ?array  $fieldData  pre-supplied answers; null means fetch them from Graph
     * @param  ?string  $formId  the lead form it was submitted on, from the webhook payload
     */
    public function __construct(
        public string $provider,
        public string $leadgenId,
        public ?array $fieldData = null,
        public ?string $formId = null,
        public bool $isTestRun = false,
    ) {}

    public function handle(
        MetaGraphClient $graph,
        MetaLeadNormaliser $normaliser,
        IncomingLeadService $leads,
        IntegrationLogger $log,
        LeadFormRouter $router,
    ): void {
        $integration = Integration::forProvider($this->provider);
        $fieldData = null;

        try {
            if (! $integration->isReady()) {
                throw new \RuntimeException(
                    'The integration is switched off or not fully configured, so the lead was not imported.'
                );
            }

            /*
             | The Graph call, unless the answers came with the job.
             |
             | A real webhook carries only an id — Meta never sends the form
             | answers — so this is where a lead actually becomes readable, and
             | it is the step that fails when a page access token expires.
             */
            $fieldData = $this->fieldData
                ?? $graph->fieldData($this->leadgenId, $integration->setting('page_access_token'));

            // a phoneless lead is now created, so a test lead — placeholder
            // answers, no digits — has to be stopped here to stay uncreated
            if ($normaliser->isMetaTestLead($fieldData)) {
                throw new \RuntimeException("A lead from Meta's Lead Ads Testing Tool; not imported.");
            }

            $normalised = $normaliser->normalise($fieldData, $this->leadgenId);

            // the form decides the project; an unmapped one falls back to the
            // integration's default and is recorded as waiting to be mapped
            $routing = $router->route($integration, $this->formId);
            $form = array_intersect_key($routing, array_flip(['form_id', 'form_name', 'routed']));

            $outcome = $leads->import(
                integration: $integration,
                externalId: $this->leadgenId,
                attributes: [
                    'first_name' => $normalised['first_name'],
                    'last_name' => $normalised['last_name'],
                    'mobile_number' => $normalised['mobile_number'],
                    'email' => $normalised['email'],
                ],
                source: $this->provider,
                projectId: $routing['project_id'],
                holderId: $routing['holder_id'],
                formId: $routing['form_id'],
                formLabel: $routing['form_name'] ?? null,
            );

            match ($outcome['result']) {
                IncomingLeadService::DUPLICATE => $log->duplicate($this->provider, $this->leadgenId, $outcome['message'], $form),
                IncomingLeadService::REPEAT => $log->linkEnquiry($outcome, $log->repeatEnquiry($this->provider, $this->leadgenId, $outcome['message'], $form, $outcome['lead']->trashed() ? null : $outcome['lead'])),
                default => $log->created($this->provider, $this->leadgenId, $outcome['lead'], $form, countAsReceived: ! $this->isTestRun),
            };

            if ($outcome['result'] === 'created' && ! $routing['routed']) {
                $router->noteUnrouted($this->provider, $routing);
            }
        } catch (Throwable $e) {
            /*
             | Logged as a readable failure, then retried only if retrying can
             | help.
             |
             | The row is what the admin reads on the Integrations page — an
             | expired token has to be visible there, not only in a log file
             | nobody opens. A transient Graph failure (timeout, 5xx, rate
             | limit) is rethrown so the queue tries again. Anything else — a
             | lead Meta has deleted, a form with no phone, a refused token —
             | gives the same answer every time, so it is failed now: one row,
             | not one per attempt, and still parked in failed_jobs where it
             | can be replayed once the cause is fixed.
             |
             | A lead from Meta's testing tool is logged as `test` instead —
             | the label only; what happens next is exactly the same.
             */
            $fieldData !== null && $normaliser->isMetaTestLead($fieldData)
                ? $log->test($this->provider, $this->leadgenId, $e->getMessage())
                : $log->failed($this->provider, $this->leadgenId, $e->getMessage());

            if ($e instanceof MetaGraphException && $e->isRetryable()) {
                throw $e;
            }

            $this->fail($e);
        }
    }
}
