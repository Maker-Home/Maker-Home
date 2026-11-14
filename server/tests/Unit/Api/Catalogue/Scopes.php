<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * What each scope of a token carries (docs/design.md API-18, API-24), written by hand: whether it carries
 * the person's roles, and whether a token of it can give a fresh proof. A scope added to the catalogue
 * adds its row here.
 */
final class Scopes
{
    /** @var array<string, array{carriesRoles: bool, canGiveFreshProof: bool}> */
    public const array ROWS = [
        'everything' => ['carriesRoles' => true, 'canGiveFreshProof' => true],
        'personalToken' => ['carriesRoles' => false, 'canGiveFreshProof' => false],
        'payLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false],
        'confirmSubscriptionLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false],
        'subscriptionsLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false],
        'stopDonationLink' => ['carriesRoles' => false, 'canGiveFreshProof' => false],
        'handOver' => ['carriesRoles' => false, 'canGiveFreshProof' => false],
    ];
}
