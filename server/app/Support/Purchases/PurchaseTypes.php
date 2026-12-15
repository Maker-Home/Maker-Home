<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Contracts\Purchases\PurchaseType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Purchases\PurchaseType as PurchaseTypeValue;
use App\Support\Stubs\WaitingStubs;

/**
 * The parts that answer each type of purchase (docs/design.md PAY-2): the part that sells a type adds its
 * class here, from its own service provider's `boot()`, under the type's value. The ground asks it before
 * a checkout is begun, before a charge is ordered, when the charge succeeds and when a purchase with
 * nothing to pay is completed. A type nobody added is named by {@see WaitingStubs}, and a purchase of it
 * cannot be made, since only its part makes one.
 */
final class PurchaseTypes
{
    /**
     * The refusal codes a type's part may answer from {@see PurchaseType::checkAvailable()}, which the ground's
     * operations that ask it declare. A part that answers another adds its line here.
     *
     * @var list<RefusalCode>
     */
    public const array REFUSALS = [
        // A membership (the joining part).
        RefusalCode::AccountExists,
        RefusalCode::AlreadyMember,
        RefusalCode::StillDependedOn,
        // A seat at an event: the event no longer takes registrations, someone it names registered since, an attendee lacks what the class requires, it no longer takes the guests, or the walk-in code it was opened with no longer lets its buyer in.
        RefusalCode::RegistrationNotHere, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::RegistrationClosed, RefusalCode::AlreadyRegistered, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::WalkInCodeRefused,
        // An item: it is no longer offered at the price, or no longer to anyone.
        RefusalCode::ItemNotOffered,
        // A change of a registration to a dearer pricing level: the registration was canceled or changed meanwhile, the level sold out or is no longer offered, or the time for the change passed.
        RefusalCode::RegistrationNotValid, RefusalCode::PricingLevelSoldOut, RefusalCode::PricingLevelChangeClosed, RefusalCode::PricingLevelChangeNotAllowed, RefusalCode::AttendanceSubmitted, RefusalCode::UnknownReference,
    ];

    /** @var array<string, \Closure(): PurchaseType> Each type's class, made when first asked, by the type's value. */
    private array $types = [];

    /**
     * Add the class of a type.
     *
     * @param  PurchaseTypeValue  $type  The type.
     * @param  \Closure(): PurchaseType  $make  Makes its class.
     *
     * @throws \LogicException When the type is added already.
     */
    public function add(PurchaseTypeValue $type, \Closure $make): void
    {
        if (isset($this->types[$type->value])) {
            throw new \LogicException("The purchase type {$type->value} is added twice.");
        }
        $this->types[$type->value] = $make;
    }

    /**
     * Whether a type has its class.
     *
     * @param  PurchaseTypeValue  $type  The type.
     */
    public function has(PurchaseTypeValue $type): bool
    {
        return isset($this->types[$type->value]);
    }

    /**
     * The class of a type.
     *
     * @param  PurchaseTypeValue  $type  The type.
     *
     * @throws \LogicException For a type nobody added, of which no purchase can have been made.
     */
    public function of(PurchaseTypeValue $type): PurchaseType
    {
        $make = $this->types[$type->value] ?? throw new \LogicException("No part answers the purchase type {$type->value}.");

        return $make();
    }
}
