<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Contracts\People\PersonRepository;
use App\Http\Requests\Feedback\SendFeedbackReportRequest;
use App\Http\Resources\Feedback\FeedbackReport;
use App\Services\Feedback\FeedbackReportResources;
use App\Services\Feedback\FeedbackReports;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Feedback\SentReport;
use App\Support\Refusal;

/**
 * Send a feedback report (docs/design.md ADM-19): what a signed-in person sends with the Feedback button on a
 * page of a frontend, which passes the Feedback widget's request on as the person. The report is the
 * widget's JSON text and is read here, held to the protocol's caps; its screenshot and recording are kept with
 * it, each refused for a type or a size a report does not take, and then nothing is stored. The sender, the
 * time it arrived and the release the server runs are the server's own; the rest is the page's claim. The id
 * the page gave the report is stored once for each sender, so a report sent again under it stores nothing and
 * is answered as the one stored. A person stores at most a number of reports an hour.
 */
final readonly class SendFeedbackReport
{
    /**
     * @param  PersonRepository  $people  The person who sends it.
     * @param  FeedbackReports  $reports  Stores it.
     * @param  FeedbackReportResources  $resources  The answer.
     */
    public function __construct(
        private PersonRepository $people,
        private FeedbackReports $reports,
        private FeedbackReportResources $resources,
    ) {}

    /**
     * Store it.
     *
     * @param  SendFeedbackReportRequest  $request  The report and its files.
     * @return FeedbackReport|Refusal A refusal with code `invalidArgument` naming the field of the report at fault;
     *                                `reportVersionUnsupported` for a report of another version of the
     *                                protocol; `attachmentTooLarge` or `attachmentRefused`, naming
     *                                `screenshot` or `video`, for a file too large or of a type a report does
     *                                not take; `noCredential` for a caller who is no person signed in;
     *                                `unavailable` when a file cannot be kept now.
     */
    public function __invoke(SendFeedbackReportRequest $request): FeedbackReport|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $sender = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($sender === null) {
            return StandardRefusals::noCredential();
        }
        $report = SentReport::read($request->report());
        if ($report instanceof Refusal) {
            return $report;
        }
        $received = $this->reports->receive($sender, $report, $request->screenshot(), $request->video());

        return $received instanceof Refusal ? $received : $this->resources->of([$received[0]])[0];
    }
}
