<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PlanTerm;
use App\ApiClient\Service;
use App\ApiClient\ServiceHolding;
use App\ApiClient\ServiceHoldingState;
use App\ApiClient\ServiceHoldingUnit;
use App\ApiClient\ServiceTakenBy;
use App\ApiClient\ServiceTerm;
use App\ApiClient\ServiceUnit;

/**
 * The words the services pages, the admin's and the member's, write for what the service operations
 * answer (docs/design.md SVC-1 to SVC-12): each price with how often it is charged, who may take a
 * service, where a holding stands, what a unit is and where, and how many units are free. A value of a
 * list this client does not know is written by {@see Words::of()}, never as the value.
 */
final class ServiceWords
{
    /** What a page says of a service whose every unit is held, in the words the server gives the reason. */
    public const string NONE_FREE = 'Every unit of this service is taken.';

    /**
     * The prices a service is offered on, joined: `$5.00 a month, or $50.00 a year`.
     *
     * @param  list<ServiceTerm>  $terms  Its terms, as the API lists them.
     * @param  bool  $offeredOnly  Whether a term taken off is left out.
     * @return string The prices; "No price" where none is left.
     */
    public static function prices(array $terms, bool $offeredOnly = true): string
    {
        $shown = [];
        foreach ($terms as $term) {
            if (! $offeredOnly || $term->offered) {
                $shown[] = MembershipWords::price($term->price, $term->term);
            }
        }

        return $shown === [] ? 'No price' : implode(', or ', $shown);
    }

    /**
     * Who may take a service.
     *
     * @param  ServiceTakenBy|string  $takenBy  As the API gives it.
     */
    public static function takenBy(ServiceTakenBy|string $takenBy): string
    {
        return match ($takenBy) {
            ServiceTakenBy::MembersInGoodStanding => 'Members take it themselves',
            ServiceTakenBy::AdminsAssign => 'Only an admin assigns it',
            default => Words::of($takenBy),
        };
    }

    /**
     * Where a holding stands today.
     *
     * @param  ServiceHoldingState|string  $state  As the API gives it.
     */
    public static function state(ServiceHoldingState|string $state): string
    {
        return match ($state) {
            ServiceHoldingState::Active => 'Active',
            ServiceHoldingState::Grace => 'Payment late',
            ServiceHoldingState::Expired => 'Expired',
            ServiceHoldingState::Ended => 'Ended',
            default => Words::of($state),
        };
    }

    /**
     * The kit's badge colour for where a holding stands.
     *
     * @param  ServiceHoldingState|string  $state  As the API gives it.
     */
    public static function stateBadge(ServiceHoldingState|string $state): string
    {
        return match ($state) {
            ServiceHoldingState::Active => 'bg-success-lt',
            ServiceHoldingState::Grace => 'bg-warning-lt',
            ServiceHoldingState::Expired => 'bg-danger-lt',
            default => 'bg-secondary-lt',
        };
    }

    /**
     * How often a holding is charged: `Every month`.
     *
     * @param  PlanTerm|string  $term  As the API gives it.
     */
    public static function term(PlanTerm|string $term): string
    {
        return MembershipWords::renews($term);
    }

    /**
     * A unit as a person finds it: `14, rack B`.
     *
     * @param  ServiceHoldingUnit|ServiceUnit  $unit  The unit, as a holding names it or as it is listed.
     */
    public static function unit(ServiceHoldingUnit|ServiceUnit $unit): string
    {
        return $unit->number.', '.$unit->location;
    }

    /**
     * How many units of a service are free: `3 of 10 free`; null for a service with no numbered units.
     *
     * @param  Service  $service  The service.
     */
    public static function freeUnits(Service $service): ?string
    {
        if ($service->units === null || $service->freeUnits === null) {
            return null;
        }

        return $service->freeUnits.' of '.$service->units.' free';
    }

    /**
     * Whether a numbered service has no unit free now.
     *
     * @param  Service  $service  The service.
     */
    public static function noneFree(Service $service): bool
    {
        return $service->freeUnits !== null && $service->freeUnits <= 0;
    }

    /**
     * Where a unit stands: free, held or retired.
     *
     * @param  ServiceUnit  $unit  The unit.
     */
    public static function unitState(ServiceUnit $unit): string
    {
        return $unit->retiredAt !== null ? 'Deleted' : ($unit->held ? 'Held' : 'Free');
    }

    /**
     * What a holding comes to next: the day it is next charged, the day it ends where its ending was
     * asked, or nothing more.
     *
     * @param  ServiceHolding  $holding  The holding.
     */
    public static function next(ServiceHolding $holding): string
    {
        if ($holding->endingAskedAt !== null && in_array($holding->state, [ServiceHoldingState::Active, ServiceHoldingState::Grace], true)) {
            return 'Ends after '.MembershipWords::day($holding->paidThrough, 'its first payment');
        }
        if ($holding->nextDueOn !== null) {
            return 'Next charged on '.MembershipWords::day($holding->nextDueOn);
        }
        if ($holding->paidThrough === null && $holding->state === ServiceHoldingState::Active) {
            return 'Its first payment is being made';
        }

        return 'Not charged again';
    }

    /**
     * Whether a holding still runs and may be asked to end.
     *
     * @param  ServiceHolding  $holding  The holding.
     */
    public static function mayEnd(ServiceHolding $holding): bool
    {
        return $holding->endingAskedAt === null && in_array($holding->state, [ServiceHoldingState::Active, ServiceHoldingState::Grace], true);
    }

    /**
     * Whether a holding's unit waits for an admin to find it empty: the holding no longer runs and its
     * unit was not found empty yet.
     *
     * @param  ServiceHolding  $holding  The holding.
     */
    public static function waitsToBeEmptied(ServiceHolding $holding): bool
    {
        return $holding->unit !== null && $holding->unitReleasedAt === null
            && in_array($holding->state, [ServiceHoldingState::Expired, ServiceHoldingState::Ended], true);
    }
}
