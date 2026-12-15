<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * One roster type as a part declares it (docs/design.md EVT-1): which page a session's instructors use for its
 * people, chosen on its program. Its key is what a program stores and a frontend matches to a screen, and its
 * name is what a frontend offers. It carries no permission and no rule, since no rule of the server changes
 * with it.
 */
final readonly class RosterType
{
    /** A key: 1 to 64 letters and digits, as a program stores it. */
    public const string KEY_PATTERN = '/^[A-Za-z0-9]{1,64}$/';

    /**
     * @param  string  $key  1 to 64 letters and digits, unique across the system.
     * @param  string  $name  What a person reads, as "Standard roster".
     *
     * @throws \InvalidArgumentException When the key is not 1 to 64 letters and digits, or the name is empty.
     */
    public function __construct(
        public string $key,
        public string $name,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException('A roster type\'s key is 1 to 64 letters and digits.');
        }
        if (trim($name) === '') {
            throw new \InvalidArgumentException('A roster type has a name.');
        }
    }
}
