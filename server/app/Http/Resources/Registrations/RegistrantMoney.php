<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Memberships\Money;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The money of one registration on the roster of a session, given only to a caller who may see its person's
 * money, as a registration's price is (EVT-8, SEC-10): what was paid for it and is not
 * refunded yet, for one canceled with its session or after it, and the payment it is owed on, where the
 * treasurer refunds it. A caller who may not see the person's money, as an instructor with only the session,
 * is given none of it.
 */
#[Example(['paymentId' => null])]
final readonly class RegistrantMoney implements PersonRecordResource
{
    /**
     * @param  ?Money  $refundOwed  What was paid for it and is not refunded yet: the treasurer refunds it (EVT-8). Null where nothing is owed back, a refund under way included.
     * @param  ?PublicId  $paymentId  The payment the money is owed on, the oldest where there are several; null where nothing is owed back.
     * @param  PublicId  $personId  The person registered, whose money it is; never written in the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?Money $refundOwed,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $paymentId,
        private PublicId $personId,
    ) {}

    /**
     * The person it belongs to: the person registered.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
