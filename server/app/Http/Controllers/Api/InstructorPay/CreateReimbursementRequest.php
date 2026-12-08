<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Contracts\People\PersonRecords;
use App\Contracts\SettingsReader;
use App\Http\Requests\InstructorPay\CreateReimbursementRequestRequest;
use App\Http\Resources\InstructorPay\ReimbursementRequest;
use App\Models\Events\Event;
use App\Services\InstructorPay\ReimbursementRequestAnswers;
use App\Services\InstructorPay\ReimbursementRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * Ask for a reimbursement on a class (docs/design.md INS-9): an instructor of the class, from its card, asks to
 * be paid back for supplies they bought for it, with the amount, what it was for and one to three pictures of
 * the receipt, all in one call, so no request stands without its receipt. Any instructor the class names asks,
 * on a class canceled or not and its attendance submitted or not, through their relationship to the class,
 * while their second factor is live. Nothing bounds the amount or how many a class takes: the treasurer reads
 * each before anything is owed. The request waits, and the treasurer's role is told of it. A repeat with the
 * same key answers the request the first call made.
 */
final readonly class CreateReimbursementRequest
{
    /**
     * @param  ReimbursementRequests  $requests  Makes the request.
     * @param  ReimbursementRequestAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who asks.
     * @param  SettingsReader  $settings  The organization's currency.
     */
    public function __construct(
        private ReimbursementRequests $requests,
        private ReimbursementRequestAnswers $answers,
        private PersonRecords $people,
        private SettingsReader $settings,
    ) {}

    /**
     * Ask.
     *
     * @param  CreateReimbursementRequestRequest  $request  The amount, what it was for and the receipts.
     * @param  Event  $eventId  The class the path names.
     * @return ReimbursementRequest|Refusal The request, waiting; a refusal: `noCredential` for a caller who is
     *                                      not a person signed in; `malformed` naming `amount.currency` for
     *                                      another currency than the organization's; `fileRefused` naming the
     *                                      receipt of another type, too large, too wide or tall, or empty;
     *                                      `unavailable` when no storage plugin can take a file now.
     */
    public function __invoke(CreateReimbursementRequestRequest $request, Event $eventId): ReimbursementRequest|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $amount = $request->amount();
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        if ($amount->currency !== $currency) {
            return StandardRefusals::malformed(['amount.currency' => "Ask in {$currency}."]);
        }
        $made = $this->requests->create($by, $eventId, $amount, $request->description(), $request->receipts());

        return $made instanceof Refusal ? $made : $this->answers->one($made);
    }
}
