<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Memberships\Money;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * One registration a cancel canceled, as the API gives it (docs/design.md EVT-7, CERT-5): the one asked
 * for, or a later registration of the same person that rested on it and was canceled with it, by its id
 * and its event's title, with what its cancel gives back under its own event's terms; nothing where
 * nothing was paid or the terms give nothing back. It is the registered person's record: the registration
 * is given to a caller who may see that person's name, what is given back only to one who may see their
 * money.
 */
final readonly class CanceledRegistration implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $registrationId  The registration canceled.
     * @param  string  $eventTitle  Its event's title.
     * @param  ?Money  $givenBack  What is given back for it, tax included; null for nothing.
     * @param  ?PublicId  $refundOrderId  The refund ordered for it, which the client may read; null for none.
     * @param  PublicId  $personId  The person registered, whose record it is; not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $registrationId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $eventTitle,
        #[Visibility(VisibilityClass::Money)] public ?Money $givenBack,
        #[Visibility(VisibilityClass::Money)] public ?PublicId $refundOrderId,
        private PublicId $personId,
    ) {}

    /**
     * The person it belongs to: the person registered.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
