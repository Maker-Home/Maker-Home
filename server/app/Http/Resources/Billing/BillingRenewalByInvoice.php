<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * How a membership renews (docs/design.md MIG-27, PAY-13): by invoice, raised on its billing day and told
 * to its payer, or charged to the saved method. It is a fact of its holder's membership.
 */
final readonly class BillingRenewalByInvoice implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $membershipId  The membership.
     * @param  PublicId  $personId  Who holds it.
     * @param  bool  $renewsByInvoice  Whether it renews by invoice.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $membershipId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public bool $renewsByInvoice,
    ) {}

    /**
     * The membership's holder.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
