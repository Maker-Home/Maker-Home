<?php

declare(strict_types=1);

namespace Tests\Support\Api\ClockWalk;

/**
 * The schemas of the resources of `app/Http/Resources/InstructorPay` whose version tag moves with the clock
 * today, which the clock walk does not check yet ({@see ClockWalkTable}).
 */
final class InstructorPay
{
    /** @var list<string> The schemas, by name. */
    public const array SCHEMAS = [
        'personInstructorPay',
    ];
}
