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
 * One registration a cancel canceled, as the API gives it (EVT-7, CERT-5): the one asked
 * for, or a registration of the same person linked to it and canceled with it, by its id
 * and its session's title, with what its cancel gives back under its own session's terms; nothing where
 * nothing was paid or the terms give nothing back; and what of it is held as credit the payer can spend,
 * where it could not go back to the method that paid (EVT-7). It is the registered person's record: the registration
 * is given to a caller who may see that person's name, what is given back only to one who may see their
 * money, and to the payer it goes back to, as a guardian who paid for a child's seat.
 */
#[Example(['registrationId' => 'Wd8fJ5kE', 'sessionTitle' => 'CNC router basics', 'refundOrderId' => 'Hn6bT2sW'])]
final readonly class CanceledRegistration implements BilledRecordResource
{
    /**
     * @param  PublicId  $registrationId  The registration canceled.
     * @param  string  $sessionTitle  Its session's title.
     * @param  ?Money  $givenBack  What is given back for it, tax included; null for nothing.
     * @param  ?PublicId  $refundOrderId  The refund ordered for it, which the client may read; null for none.
     * @param  ?Money  $heldAsCredit  What of its lines is held as credit the payer can spend; null for nothing.
     * @param  PublicId  $personId  The person registered, whose record it is; not a field of the answer.
     * @param  ?PublicId  $payerId  The one payer what is given back and held as credit goes to; null where nothing is, or where it goes to more than one. Not a field of the answer.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $registrationId,
        #[AlwaysPresent] public string $sessionTitle,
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
    public function personId(): PublicId
    {
        return $this->personId;
    }

    /**
     * The person it is billed to: the payer what is given back goes to.
     */
    #[\Override]
    public function payerId(): ?PublicId
    {
        return $this->payerId;
    }
}
