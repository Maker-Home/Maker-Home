<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The permission keys of the area system, as the catalogue must give them (docs/design.md API-10, PRM-2,
 * PRM-12, PRM-14, PRM-15, R190), written by hand: for each key its level (`apart` where it stands apart
 * from the levels), the relationships to a record that also give it, whether it is for a person only,
 * whether holding it reads personal data, whether good standing gives it, and the types of record a
 * holding of it may be limited to. A key added to the area adds its row here.
 */
final class SystemPermissions
{
    /** The area every key here belongs to. */
    public const string AREA = 'system';

    /** @var array<string, array{level: string, relationships: list<string>, personOnly: bool, readsPersonalData: bool, heldInGoodStanding: bool, mayBeLimitedTo: list<string>}> */
    public const array ROWS = [
        'system.globalAdmin' => ['level' => 'apart', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.role.view' => ['level' => 'view', 'relationships' => ['own'], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.client.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.client.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.integrationKey.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.integrationKey.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.plugin.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.pluginPage.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.plugin.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.plugin.changeKeys' => ['level' => 'apart', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.webhookSubscription.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.webhookSubscription.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.webhookDelivery.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.webhookDelivery.replay' => ['level' => 'work', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.incomingWebhook.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.incomingWebhook.replay' => ['level' => 'work', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.job.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.job.schedule' => ['level' => 'manage', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.job.retry' => ['level' => 'work', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.audit.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.log.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.backup.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.rateLimit.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.address.block' => ['level' => 'manage', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.setting.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.setting.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.import.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.import.run' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.queue.work' => ['level' => 'none', 'relationships' => ['queueRole'], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.queue.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.callerAddress.state' => ['level' => 'apart', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.checkout.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.checkout.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        // Signing in on a frontend.
        'system.signIn.pass' => ['level' => 'apart', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        // The search part.
        'system.search.own' => ['level' => 'none', 'relationships' => ['own'], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.search.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'system.search.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
    ];
}
