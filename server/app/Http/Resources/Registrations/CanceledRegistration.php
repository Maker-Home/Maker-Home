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
 * One registration a cancel canceled, as the API gives it (docs/design.md EVT-7, CERT-5): the one asked
 * for, or a later registration of the same person that rested on it and was canceled with it, by its id
 * and its event's title, with what its cancel gives back under its own event's terms; nothing where
 * nothing was paid or the terms give nothing back; and what of it is held as credit the payer can spend,
 * where it could not go back to the method that paid (EVT-7). It is the registered person's record: the registration
 * is given to a caller who may see that person's name, what is given back only to one who may see their
 * money, and to the payer it goes back to, as a guardian who paid for a child's seat.
 */
final readonly class CanceledRegistration implements BilledRecordAnswer
{
    /**
     * @param  PublicId  $registrationId  The registration canceled.
     * @param  string  $eventTitle  Its event's title.
     * @param  ?Money  $givenBack  What is given back for it, tax included; null for nothing.
     * @param  ?PublicId  $refundOrderId  The refund ordered for it, which the client may read; null for none.
     * @param  ?Money  $heldAsCredit  What of its lines is held as credit the payer can spend; null for nothing.
     * @param  PublicId  $personId  The person registered, whose record it is; not a field of the answer.
     * @param  ?PublicId  $payerId  The one payer what is given back and held as credit goes to; null where nothing is, or where it goes to more than one. Not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $registrationId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $eventTitle,
        #[Visibility(VisibilityClass::Money)] public ?Money $givenBack,
        #[Visibility(VisibilityClass::Money)] public ?PublicId $refundOrderId,
        #[Visibility(VisibilityClass::Money)] public ?Money $heldAsCredit,
        private PublicId $personId,
        private ?PublicId $payerId = null,
    ) {}

    /**
     * The person it belongs to: the person registered.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }

    /**
     * The person it is billed to: the payer what is given back goes to.
     */
    #[\Override]
    public function billedTo(): ?PublicId
    {
        return $this->payerId;
    }
}
