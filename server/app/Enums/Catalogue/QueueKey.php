<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The queues of work that needs a person (docs/design.md QUE-1, QUE-3): the catalogue
 * `x-catalogues.queues`. Which roles work a queue is data on the queue; the role it starts with is here,
 * and what its items tell of a person.
 */
enum QueueKey: string
{
    /** A member under 18 with no guardian on record (AGE-8). */
    case GuardianMissing = 'guardianMissing';

    /** A person whose email bounces and who has no other working channel (NTF-6). */
    case Unreachable = 'unreachable';

    /** An integration key that should call regularly and has not (INT-14). */
    case GoneQuiet = 'goneQuiet';

    /** A failed job, a failed hook delivery or a provider fault (LOG-5). */
    case SystemFaults = 'systemFaults';

    /** A security event counted past the number its kind's setting gives, or a key calling from a new address (SEC-28). */
    case SecurityEvents = 'securityEvents';

    /**
     * The visibility classes of a person's fields that an item of the queue tells of the person it is
     * about (SEC-10, R106): a caller who may not see all of them for that person is not given the item.
     * A queue whose items are about no person tells none.
     *
     * @return list<VisibilityClass>
     */
    public function tells(): array
    {
        return match ($this) {
            self::GuardianMissing => [VisibilityClass::Name, VisibilityClass::Profile, VisibilityClass::Age],
            self::Unreachable => [VisibilityClass::Name, VisibilityClass::Profile],
            self::GoneQuiet, self::SystemFaults, self::SecurityEvents => [],
        };
    }

    /**
     * The name of the role the queue is given to when the system starts (QUE-3).
     */
    public function startingRole(): string
    {
        return match ($this) {
            self::GuardianMissing => 'Membership',
            self::Unreachable => 'Membership',
            self::GoneQuiet => 'System admin',
            self::SystemFaults => 'System admin',
            self::SecurityEvents => 'System admin',
        };
    }
}
