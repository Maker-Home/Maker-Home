<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Models\People\Person;

/**
 * A code that confirms a phone number, just made and not yet texted (docs/design.md SEC-14, LOG-3): who it
 * is for, the number it goes to, the code itself and the minutes it works for. It lives only until it is
 * handed to the notifier, which puts the code in the text and nowhere else.
 */
final readonly class MadePhoneCode
{
    /**
     * @param  Person  $person  Whose number it confirms.
     * @param  string  $number  The number it goes to, in full form.
     * @param  string  $code  The code, six digits.
     * @param  int  $minutes  The whole minutes it works for, at least one.
     */
    public function __construct(
        public Person $person,
        public string $number,
        #[\SensitiveParameter] public string $code,
        public int $minutes,
    ) {}
}
