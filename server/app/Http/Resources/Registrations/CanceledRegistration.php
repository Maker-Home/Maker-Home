<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Memberships\Money;
use App\Support\PublicId;

/**
 * One registration a cancel canceled, as the API gives it (docs/design.md EVT-7, CERT-5): the one asked
 * for, or a later registration of the same person that rested on it and was canceled with it, with what
 * its cancel gives back under its own event's terms; nothing where nothing was paid or the terms give
 * nothing back.
 */
final readonly class CanceledRegistration
{
    /**
     * @param  PublicId  $registrationId  The registration canceled.
     * @param  ?Money  $givenBack  What is given back for it, tax included; null for nothing.
     * @param  ?PublicId  $refundOrderId  The refund ordered for it, which the client may read; null for none.
     */
    public function __construct(
        public PublicId $registrationId,
        public ?Money $givenBack,
        public ?PublicId $refundOrderId,
    ) {}
}
