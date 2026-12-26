<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\LegacySubscriptions\LegacySubscriptionState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A subscription that a payment company runs itself for a membership, as the API gives it (PAY-53,
 * PAY-58, PAY-59): what the company reports of it, how it was linked, and where the
 * member's move to a saved method stands, in its three steps, each a day once it is done. Where it stands
 * is worked out when it is read, from its record, its history and the payer's saved method, and nothing is
 * stored for it (P6). How a payer cancels it at the company comes from its plugin, since the core names
 * no company (P3). Every field is the money of the person it pays for, who is named whole; the note of an
 * end an admin recorded is what admins record for their own work.
 */
#[Example(['id' => 'Bs5kD8tL', 'pluginId' => 'Pm3xR7cV', 'providerReference' => 'sub_sample_8812', 'payerEmail' => 'payer@example.org', 'membershipId' => 'Jx4pS9mC', 'intervalMonths' => 1, 'state' => 'active', 'paymentLate' => false, 'linkedBy' => 'import', 'lastPaymentOn' => '2030-04-15', 'nextPaymentExpectedOn' => '2030-05-15', 'endedAt' => null, 'savedMethodOn' => null, 'canceledAtProviderOn' => null, 'billedHereFrom' => null, 'cancelUrl' => 'https://pay.example.org/account/subscriptions', 'cancelInstructions' => 'Sign in at the payment company, open Subscriptions, and cancel the one for Sample Workshop.', 'endNote' => null])]
final readonly class LegacySubscription implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The subscription's id.
     * @param  PublicId  $pluginId  The plugin whose payment company runs it.
     * @param  ?string  $providerReference  The payment company's own id for it; null until a notice of it gives one.
     * @param  ?string  $payerEmail  The payer's email address at the payment company; null where none is known.
     * @param  Reference  $person  The person it pays for.
     * @param  PublicId  $membershipId  The membership it pays for.
     * @param  ?Money  $amount  The amount last seen: the newest report's that gives one, or else the amount it was made with; null where none is known.
     * @param  ?int  $intervalMonths  The months each payment is for, last seen as the amount is; null where none is known.
     * @param  LegacySubscriptionState  $state  Where it stands.
     * @param  bool  $paymentLate  Whether its next payment is late past the setting's days with no word from the payment company, while it is active.
     * @param  LegacySubscriptionLinkedBy  $linkedBy  How it came to name its membership.
     * @param  ?string  $lastPaymentOn  The day of its newest payment reported, in the organization's time zone; null where none was.
     * @param  ?string  $nextPaymentExpectedOn  The day its next payment is expected, one interval after the last; null where it has ended or no payment was reported.
     * @param  ?\DateTimeInterface  $endedAt  When its end was recorded: the payment company's time of its report, or when an admin recorded it; null while it is active.
     * @param  ?string  $savedMethodOn  The first step of the move: the day the membership's payer saved the method the schedule can charge now; null where they have none.
     * @param  ?string  $canceledAtProviderOn  The second step: the day it ended at the payment company, as its report or an admin gives it; null while it is active.
     * @param  ?string  $billedHereFrom  The third step: once it has ended, the day after the membership's paid-through day, from which the membership is billed here; null while it is active, or while the membership has no paid-through day.
     * @param  ?string  $cancelUrl  The https address of the payment company's page where a payer cancels it; null where its plugin is not installed.
     * @param  ?string  $cancelInstructions  The steps there, in plain words; null where its plugin is not installed.
     * @param  ?string  $endNote  The note of the admin who recorded its end; null where a report gave the end, or it is active.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $pluginId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $providerReference,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $payerEmail,
        #[AlwaysPresent] #[References('person')] public Reference $person,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $membershipId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?Money $amount,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?int $intervalMonths,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LegacySubscriptionState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public bool $paymentLate,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LegacySubscriptionLinkedBy $linkedBy,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $lastPaymentOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $nextPaymentExpectedOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $endedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $savedMethodOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $canceledAtProviderOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $billedHereFrom,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public ?string $cancelUrl,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public ?string $cancelInstructions,
        #[Visibility(VisibilityClass::Admin)] public ?string $endNote,
    ) {}

    /** The person it pays for. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->person->id;
    }
}
