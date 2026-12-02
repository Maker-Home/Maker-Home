<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * What each rate limit class counts a call by (docs/design.md SEC-7, SEC-14), written by hand. A class
 * added to the catalogue adds its row here.
 */
final class RateLimitClasses
{
    /** @var array<string, list<string>> */
    public const array ROWS = [
        'publicReading' => ['address'],
        'publicWriting' => ['address', 'target'],
        'signIn' => ['address', 'target'],
        'signInStep' => ['address'],
        'checkout' => ['address', 'target'],
        'signedInMember' => ['person', 'token', 'target'],
        'admin' => ['person', 'key', 'target'],
        'integration' => ['key'],
        'accessCheck' => ['key', 'target'],
        'incomingNotification' => ['address'],
        'classScheduling' => ['person'],
        'checkIn' => ['person', 'token'],
        'eventWalkInCode' => ['person'],
        'feedbackReport' => ['person'],
        'registrationMessage' => ['person'],
    ];
}
