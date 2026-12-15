<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * What each scope of a token carries (docs/design.md API-18, API-24, PRM-15), written by hand: whether it
 * carries the person's roles, whether a token of it can give a reauthentication, whether it reaches another
 * person's records through a relationship on record, and whether it was issued for one record and reaches
 * that record alone (SEC-32, SEC-33); and for an entry of a personal token's choice, the area it is for and
 * whether it changes (API-18), null for every other scope. A scope added to the catalogue adds its row here.
 */
final class Scopes
{
    /** @var array<string, array{carriesRoles: bool, canReauthenticate: bool, reachesOthers: bool, issuedForOneRecord: bool, area: ?string, changes: bool}> */
    public const array ROWS = [
        'everything' => ['carriesRoles' => true, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => null, 'changes' => false],
        'membersRead' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'members', 'changes' => false],
        'membersChange' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'members', 'changes' => true],
        'moneyRead' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'money', 'changes' => false],
        'moneyChange' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'money', 'changes' => true],
        'eventsRead' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'events', 'changes' => false],
        'eventsChange' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'events', 'changes' => true],
        'certificationsRead' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'certifications', 'changes' => false],
        'certificationsChange' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'certifications', 'changes' => true],
        'accessRead' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'access', 'changes' => false],
        'accessChange' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'access', 'changes' => true],
        'messagesRead' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'messages', 'changes' => false],
        'messagesChange' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'messages', 'changes' => true],
        'reportsRead' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'reports', 'changes' => false],
        'reportsChange' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'reports', 'changes' => true],
        'systemRead' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'system', 'changes' => false],
        'systemChange' => ['carriesRoles' => false, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => 'system', 'changes' => true],
        'rolePowers' => ['carriesRoles' => true, 'canReauthenticate' => true, 'reachesOthers' => true, 'issuedForOneRecord' => false, 'area' => null, 'changes' => false],
        'payLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'confirmSubscriptionLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'subscriptionsLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'manageRegistrationLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'confirmRegistrationAddressLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'waitlistEntryLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'membershipInvitationLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'signatureRequestLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'noShowAppealLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'sessionReviewLink' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
        'handOver' => ['carriesRoles' => false, 'canReauthenticate' => false, 'reachesOthers' => false, 'issuedForOneRecord' => true, 'area' => null, 'changes' => false],
    ];
}
