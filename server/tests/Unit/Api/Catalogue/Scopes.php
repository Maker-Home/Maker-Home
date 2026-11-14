<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * What each scope of a token carries (docs/design.md API-18, API-24, PRM-15), written by hand: whether it
 * carries the person's roles, whether a token of it can give a fresh proof, and whether it reaches another
 * person's records through a relationship on record. A scope added to the catalogue adds its row here.
 */
final class Scopes
{
    /** @var array<string, array{carriesRoles: bool, canGiveFreshProof: bool, reachesOthers: bool}> */
    public const array ROWS = [
        'everything' => ['carriesRoles' => true, 'canGiveFreshProof' => true, 'reachesOthers' => true],
        'personalToken' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false],
        'payLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false],
        'confirmSubscriptionLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false],
        'subscriptionsLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false],
        'stopDonationLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false],
        'handOver' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false],
    ];
}
