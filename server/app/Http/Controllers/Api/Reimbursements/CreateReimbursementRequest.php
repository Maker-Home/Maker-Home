<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reimbursements;

use App\Contracts\SettingsReader;
use App\Http\Requests\Reimbursements\CreateReimbursementRequestRequest;
use App\Http\Resources\Reimbursements\ReimbursementRequest;
use App\Models\People\Person;
use App\Services\Reimbursements\ReimbursementRequestResources;
use App\Services\Reimbursements\ReimbursementRequests;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * Ask for a reimbursement (docs/design.md PAY-74): a person asks to be paid back for something they bought for
 * the organization, from their own Billing, with the amount, what it was for, the way they ask for it, paid out
 * or credit, and one to three pictures of the receipt, all in one call, so no request stands without its
 * receipt. A person asks for their own alone, which every person signed in may. Asked from a session's card, it
 * names the session, which must name the person as an instructor, canceled or not and its attendance submitted or
 * not. Nothing bounds the amount or how many a person asks: the treasurer reads each before anything is owed.
 * The request waits, and the treasurer's role is told of it. A repeat with the same key answers the request the
 * first call made.
 */
final readonly class CreateReimbursementRequest
{
    /**
     * @param  ReimbursementRequests  $requests  Makes the request.
     * @param  ReimbursementRequestResources  $resources  The answer.
     * @param  SettingsReader  $settings  The organization's currency.
     */
    public function __construct(
        private ReimbursementRequests $requests,
        private ReimbursementRequestResources $resources,
        private SettingsReader $settings,
    ) {}

    /**
     * Ask.
     *
     * @param  CreateReimbursementRequestRequest  $request  The amount, what it was for, the way, the class and the receipts.
     * @param  Person  $personId  The person the path names, who asks for themselves.
     * @return ReimbursementRequest|Refusal The request, waiting; a refusal: `invalidArgument` naming `amount.currency`
     *                                      for another currency than the organization's; `unknownReference`
     *                                      naming `sessionId` for a class that is not there or does not name the
     *                                      person as an instructor; `fileRefused` naming the receipt of another
     *                                      type, too large, too wide or tall, or empty; `unavailable` when no
     *                                      storage plugin can take a file now.
     */
    public function __invoke(CreateReimbursementRequestRequest $request, Person $personId): ReimbursementRequest|Refusal
    {
        $amount = $request->amount();
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        if ($amount->currency !== $currency) {
            return StandardRefusals::invalidArgument(['amount.currency' => "Ask in {$currency}."]);
        }
        $made = $this->requests->create($personId, $request->sessionId(), $amount, $request->description(), $request->way(), $request->receipts());

        return $made instanceof Refusal ? $made : $this->resources->one($made);
    }
}
