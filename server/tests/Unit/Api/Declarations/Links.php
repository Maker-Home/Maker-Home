<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `links` declares, written by hand: the table the route walk holds every
 * route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here, and a
 * declaration changed on a route is changed here too, on purpose. A row holds `namesPerson` always, and
 * says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class Links
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'endLinkSession' => [
            'permission' => 'members.linkToken.end',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['confirmRegistrationAddressLink', 'confirmSubscriptionLink', 'manageRegistrationLink', 'membershipInvitationLink', 'payLink', 'saveMethodLink', 'stopDonationLink', 'subscriptionsLink', 'waitlistEntryLink'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'exchangeSinglePurposeLink' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['linkRefused'],
            'answerStatus' => 201,
        ],
    ];
}
