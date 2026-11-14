<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * What each scope of a token carries (docs/design.md API-18, API-24, PRM-15), written by hand: whether it
 * carries the person's roles, whether a token of it can give a fresh proof, whether it reaches another
 * person's records through a relationship on record, and whether it was issued for one record and reaches
 * that record alone (SEC-32, SEC-33). A scope added to the catalogue adds its row here.
 */
final class Scopes
{
    /** @var array<string, array{carriesRoles: bool, canGiveFreshProof: bool, reachesOthers: bool, issuedForOneRecord: bool}> */
    public const array ROWS = [
        'everything' => ['carriesRoles' => true, 'canGiveFreshProof' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false],
        'personalToken' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false, 'issuedForOneRecord' => false],
        'payLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true],
        'confirmSubscriptionLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true],
        'subscriptionsLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true],
        'stopDonationLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true],
        'handOver' => ['carriesRoles' => false, 'canGiveFreshProof' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true],
    ];
}
