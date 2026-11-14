<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The role each queue starts with (docs/design.md R59, R108), written by hand, by the role's name as the
 * starting roles give it. A queue added to the catalogue adds its row here.
 */
final class Queues
{
    /** @var array<string, string> */
    public const array ROWS = [
        'guardianMissing' => 'Membership',
        'unreachable' => 'Membership',
        'goneQuiet' => 'System admin',
        'systemFaults' => 'System admin',
        'securityEvents' => 'System admin',
        'paymentsToRecover' => 'Membership',
        'leaving' => 'Membership',
        'sourceOutOfStep' => 'Membership',
        'expiredServices' => 'Membership',
        'disputes' => 'Treasurer',
        'paymentsWithNoMember' => 'Treasurer',
    ];
}
