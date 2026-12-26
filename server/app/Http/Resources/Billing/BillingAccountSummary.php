<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\PersonRecordResource;
use App\Enums\Billing\AccountInclude;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\LegacySubscriptions\LegacySubscription;
use App\Http\Resources\Memberships\Money;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * One payer's account (PAY-32), the same for the member and for an admin: the billing day,
 * the next charge with its lines, taxes and total, what is owed and overdue, the credit, the saved
 * method's hints, each thing billed with its term and its last day paid for, and each subscription a
 * payment company runs itself that pays or paid for a membership billed to them, with where its member's
 * move to a saved method stands (PAY-59). A read that names includes carries them beside the account (API-25).
 */
#[Example(['personId' => 'Lt4wQ9zN', 'billingDay' => '2030-01-15', 'includable' => ['paymentMethods'], 'includeWaiting' => []])]
final readonly class BillingAccountSummary implements PersonRecordResource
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
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer. Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<AccountInclude>  $includable  Every include this caller may be given for this account, asked for or not, one that waits among them. Given only by a read that sent `include`.
     * @param  ?list<AccountInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication. Given only by a read that sent `include`.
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
        /** @var array<string, object> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(AccountInclude::class)] public ?array $included = null,
        /** @var list<AccountInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(AccountInclude::class)] public ?array $includable = null,
        /** @var list<AccountInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(AccountInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The account with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::accountIncludes($included->includable),
            'includeWaiting' => self::accountIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of an account among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<AccountInclude>
     */
    private static function accountIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof AccountInclude));
    }

    /** The payer. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
