<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\LegacySubscriptions\LegacySubscriptionDifferenceType;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One difference between a legacy subscription on record and the payment company's own, as the API gives
 * it (MIG-35): what is on record of it, what the payment company's payments say of it, and
 * how the two differ. A difference of the check of what the listener would have recorded (MIG-37) gives
 * the shadow row's amount and day in place of what is on record, and the one payment's in place of what the
 * company's payments say. Every field is the money of the person it pays for, who is named whole; a
 * subscription no record here has names nobody, and is a record of nobody yet, given only to a caller who
 * sees everyone's.
 */
#[Example(['type' => 'notActiveAtProvider', 'legacySubscriptionId' => null, 'providerReference' => 'sub_sample_8812', 'payerEmail' => 'payer@example.org', 'intervalMonthsHere' => null, 'lastPaymentOnHere' => null, 'intervalMonthsAtProvider' => 1, 'lastPaidOnAtProvider' => '2030-04-15', 'paymentsAtProvider' => 6])]
final readonly class LegacySubscriptionDifference implements PersonRecordResource
{
    /**
     * @param  LegacySubscriptionDifferenceType  $type  How they differ.
     * @param  ?PublicId  $legacySubscriptionId  The subscription on record; null where none has the payment company's id.
     * @param  ?Reference  $person  The person it pays for; null where no subscription on record has the payment company's id.
     * @param  ?string  $providerReference  The payment company's own id for the subscription; null where the record has none.
     * @param  ?string  $payerEmail  The payer's email address: the record's, or else the one the payment company gave with its newest payment; null where neither is known.
     * @param  ?Money  $amountHere  The amount on record, as last seen, or the shadow row's; null where none is known or none is on record.
     * @param  ?int  $intervalMonthsHere  The interval on record, in months; null where none is known or none is on record.
     * @param  ?string  $lastPaymentOnHere  The day of the newest payment reported on record, or the shadow row's day, in the organization's time zone; null where none was.
     * @param  ?Money  $amountAtProvider  The amount of the payment company's last payment read, or of the one payment the shadow row is set beside; null where none was read.
     * @param  ?int  $intervalMonthsAtProvider  The months between the payment company's two newest payments read; null where fewer than two were.
     * @param  ?string  $lastPaidOnAtProvider  The day of the payment company's last payment read, or of the one payment the shadow row is set beside, in the organization's time zone; null where none was read.
     * @param  int  $paymentsAtProvider  How many of its payments were read at the payment company.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LegacySubscriptionDifferenceType $type,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $legacySubscriptionId,
        #[AlwaysPresent] #[References('person')] public ?Reference $person,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $providerReference,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $payerEmail,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?Money $amountHere,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?int $intervalMonthsHere,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $lastPaymentOnHere,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?Money $amountAtProvider,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?int $intervalMonthsAtProvider,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $lastPaidOnAtProvider,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public int $paymentsAtProvider,
    ) {}

    /** The person it pays for; null for a subscription no record here has. */
    #[\Override]
    public function personId(): ?PublicId
    {
        return $this->person?->id;
    }
}
