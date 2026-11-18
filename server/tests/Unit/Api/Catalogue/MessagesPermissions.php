<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The permission keys of the area messages, as the catalogue must give them (docs/design.md API-10, PRM-2,
 * PRM-12, PRM-14, PRM-15, R190), written by hand: for each key its level (`apart` where it stands apart
 * from the levels), the relationships to a record that also give it, whether it is for a person only,
 * whether holding it reads personal data, whether good standing gives it, and the types of record a
 * holding of it may be limited to. A key added to the area adds its row here.
 */
final class MessagesPermissions
{
    /** The area every key here belongs to. */
    public const string AREA = 'messages';

    /** @var array<string, array{level: string, relationships: list<string>, personOnly: bool, readsPersonalData: bool, heldInGoodStanding: bool, mayBeLimitedTo: list<string>}> */
    public const array ROWS = [
        'messages.notification.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.notification.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.record.view' => ['level' => 'view', 'relationships' => ['own'], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.chatAccount.tie' => ['level' => 'edit', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.preference.view' => ['level' => 'view', 'relationships' => ['own'], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.preference.change' => ['level' => 'none', 'relationships' => ['own'], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.textConsent.give' => ['level' => 'none', 'relationships' => ['own', 'scopeSubject'], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.textConsent.withdraw' => ['level' => 'edit', 'relationships' => ['own'], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.subscription.own' => ['level' => 'none', 'relationships' => ['own', 'scopeSubject'], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.list.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.list.viewMembers' => ['level' => 'edit', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.list.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.blast.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.blast.write' => ['level' => 'edit', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.blast.send' => ['level' => 'edit', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['mailingList']],
        'messages.channel.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.channel.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.document.read' => ['level' => 'none', 'relationships' => ['audience'], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.document.viewAll' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'messages.document.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
    ];
}
