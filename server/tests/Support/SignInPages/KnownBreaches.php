<?php

declare(strict_types=1);

namespace Tests\Support\SignInPages;

use App\Contracts\SignInPages\BreachedPasswords;

/**
 * The fake source of breached passwords: it knows the passwords it is given, and no other, and counts
 * how often it is asked.
 */
final class KnownBreaches implements BreachedPasswords
{
    /** How many times it was asked. */
    public int $asked = 0;

    /**
     * @param  list<string>  $breached  The passwords known to have been breached.
     */
    public function __construct(private readonly array $breached) {}

    /**
     * Whether the password is one of those given.
     *
     * @param  string  $password  The password being chosen.
     */
    #[\Override]
    public function isKnownBreached(#[\SensitiveParameter] string $password): bool
    {
        $this->asked++;

        return in_array($password, $this->breached, true);
    }
}
