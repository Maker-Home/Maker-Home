<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\LegacySubscriptions\LegacySubscription;
use App\Http\Resources\Memberships\Money;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * One payer's account (docs/design.md PAY-32), the same for the member and for an admin: the billing day,
 * the next charge with its lines, taxes and total, what is owed and overdue, the credit, the saved
 * method's hints, each thing billed with its term and its last day paid for, and each subscription a
 * payment company runs itself that pays or paid for a membership billed to them, with where its member's
 * move to a saved method stands (PAY-59).
 */
final readonly class BillingAccountSummary implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $personId  The payer.
     * @param  ?string  $billingDay  The day, `Y-m-d`, the billing day of the soonest renewing membership is counted from; null where none has one.
     * @param  ?BillingNextCharge  $nextCharge  What falls due next, priced as it would be charged today; null where nothing will fall due, or it cannot be priced now.
     * @param  Money  $owed  What is still owed on every invoice to them.
     * @param  Money  $overdue  What of that is past its due day.
     * @param  Money  $inCredit  What they have in credit to spend, which is spent on a charge before the saved method is.
     * @param  ?BillingSavedMethodHints  $savedMethod  The hints of the saved method renewals are charged to; null where none is saved, or the caller may not see it.
     * @param  list<BillingThing>  $things  Each thing billed to them.
     * @param  list<LegacySubscription>  $legacySubscriptions  Each subscription a payment company runs itself that pays or paid for a membership billed to them, an ended one included, the oldest first.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public ?string $billingDay,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public ?BillingNextCharge $nextCharge,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public Money $owed,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public Money $overdue,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public Money $inCredit,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public ?BillingSavedMethodHints $savedMethod,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public array $things,
        /** @var list<LegacySubscription> */
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public array $legacySubscriptions,
    ) {}

    /**
     * The payer.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
