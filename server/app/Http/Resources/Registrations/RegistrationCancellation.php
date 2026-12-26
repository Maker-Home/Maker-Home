<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Contracts\BilledRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Memberships\Money;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A registration canceled, as the API gives it (EVT-7, PAY-10): the registration, and what
 * its cancel gives back under the session's terms, ordered at the payment company and on its way; nothing
 * where nothing was paid or the terms give nothing back. Where registrations of the person linked to it
 * were canceled with it (CERT-5), `canceled` names each registration canceled, the one asked
 * for first, by its id and its session's title, with what was given back for each. Where what a person's own
 * cancel gives back cannot go back to the method that paid, as a seat paid in cash, it is held as credit the
 * payer can spend at once, and `heldAsCredit` says how much, of the registration asked for and of each one
 * canceled (EVT-7). The same answer is given
 * however often it is asked. It is the registered person's record, given only to a caller who may see
 * that person's name, so a guardian who cancels a child's registrations reads the list; what is given back
 * only to one who may see their money, and to the payer it goes back to, as a guardian who paid for a
 * child's seat, where every refund and every credit of the cancel goes to that one payer (SEC-10).
 */
#[Example(['refundOrderId' => null])]
final readonly class RegistrationCancellation implements BilledRecordResource
{
    /**
     * @param  Registration  $registration  The registration, canceled.
     * @param  ?Money  $givenBack  What is given back, tax included; null for nothing.
     * @param  ?PublicId  $refundOrderId  The refund ordered, which the client may read; null for none.
     * @param  list<CanceledRegistration>  $canceled  Each registration this cancel canceled, the one asked for first, then those canceled with it, the earliest session first, with what was given back for each.
     * @param  ?Money  $heldAsCredit  What of the registration's lines is held as credit the payer can spend, given back where it could not go back to the method that paid; null for nothing.
     * @param  ?PublicId  $payerId  The one payer every refund and credit of the cancel goes to; null where nothing is given back, or where it goes to more than one. Not a field of the answer.
     */
    public function __construct(
        #[AlwaysPresent] public Registration $registration,
        #[Visibility(VisibilityClass::Money)] public ?Money $givenBack,
        #[Visibility(VisibilityClass::Money)] public ?PublicId $refundOrderId,
        public array $canceled,
        #[Visibility(VisibilityClass::Money)] public ?Money $heldAsCredit = null,
        private ?PublicId $payerId = null,
    ) {}

    /**
     * The person it belongs to: the person registered.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->registration->personId();
    }

    /**
     * The person it is billed to: the one payer what is given back goes to.
     */
    #[\Override]
    public function payerId(): ?PublicId
    {
        return $this->payerId;
    }
}
