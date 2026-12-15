<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The permissions each layout of a screen needs (docs/design.md HW-9, HW-14, SEC-67), written by hand: a
 * key holds them only while its hardware shows that layout. A layout added to the catalogue adds its row
 * here.
 */
final class HardwareLayouts
{
    /** @var array<string, list<string>> */
    public const array ROWS = [
        'whosHere' => ['access.presence.view'],
        'upcomingSessions' => [],
        'whosHereAndUpcomingSessions' => ['access.presence.view'],
        'signAgreement' => ['events.signatureRequest.create'],
    ];
}
