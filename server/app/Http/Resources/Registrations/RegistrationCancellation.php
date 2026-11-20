<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Contracts\BilledRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Memberships\Money;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * A registration canceled, as the API gives it (docs/design.md EVT-7, PAY-10): the registration, and what
 * its cancel gives back under the event's terms, ordered at the payment company and on its way; nothing
 * where nothing was paid or the terms give nothing back. Where later registrations of the person rested
 * on it and were canceled with it (CERT-5), `canceled` names each registration canceled, the one asked
 * for first, by its id and its event's title, with what was given back for each. Where what a person's own
 * cancel gives back cannot go back to the method that paid, as a seat paid in cash, it is held as credit the
 * payer can spend at once, and `heldAsCredit` says how much, of the registration asked for and of each one
 * canceled (EVT-7). The same answer is given
 * however often it is asked. It is the registered person's record, given only to a caller who may see
 * that person's name, so a guardian who cancels a child's registrations reads the list; what is given back
 * only to one who may see their money, and to the payer it goes back to, as a guardian who paid for a
 * child's seat, where every refund and every credit of the cancel goes to that one payer (SEC-10).
 */
final readonly class RegistrationCancellation implements BilledRecordAnswer
{
    /**
     * @param  Registration  $registration  The registration, canceled.
     * @param  ?Money  $givenBack  What is given back, tax included; null for nothing.
     * @param  ?PublicId  $refundOrderId  The refund ordered, which the client may read; null for none.
     * @param  list<CanceledRegistration>  $canceled  Each registration this cancel canceled, the one asked for first, then those canceled with it, each class's first meeting first, with what was given back for each.
     * @param  ?Money  $heldAsCredit  What of the registration's lines is held as credit the payer can spend, given back where it could not go back to the method that paid; null for nothing.
     * @param  ?PublicId  $payerId  The one payer every refund and credit of the cancel goes to; null where nothing is given back, or where it goes to more than one. Not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public Registration $registration,
        #[Visibility(VisibilityClass::Money)] public ?Money $givenBack,
        #[Visibility(VisibilityClass::Money)] public ?PublicId $refundOrderId,
        #[Visibility(VisibilityClass::Name)] public array $canceled,
        #[Visibility(VisibilityClass::Money)] public ?Money $heldAsCredit = null,
        private ?PublicId $payerId = null,
    ) {}

    /**
     * The person it belongs to: the person registered.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->registration->belongsTo();
    }

    /**
     * The person it is billed to: the one payer what is given back goes to.
     */
    #[\Override]
    public function billedTo(): ?PublicId
    {
        return $this->payerId;
    }
}
