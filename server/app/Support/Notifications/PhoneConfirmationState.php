<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use Carbon\CarbonImmutable;

/**
 * Where confirming a person's phone number stands (docs/design.md SEC-14, MSG-9): the number in full form,
 * whether it is confirmed as theirs and texts reach it, and, while a code is out, when that code stops
 * working.
 */
final readonly class PhoneConfirmationState
{
    /**
     * @param  string  $phone  The number, in full form.
     * @param  bool  $confirmed  Whether it is confirmed as the person's and is not on the list of numbers that stopped working.
     * @param  ?CarbonImmutable  $codeExpiresAt  When the code asked for stops working; null when none was asked by this call.
     */
    public function __construct(
        public string $phone,
        public bool $confirmed,
        public ?CarbonImmutable $codeExpiresAt,
    ) {}
}
