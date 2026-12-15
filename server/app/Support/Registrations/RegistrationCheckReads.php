<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Certifications\Certification;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationDetailsReader;
use App\Support\People\AgeOnRecord;
use App\Support\Sessions\SessionRuleSet;

/**
 * What the checks of registering read about some sessions and some people, each fact read the first time a
 * check asks it, for every session of the set at once, and kept only as long as this object: one call of
 * the checks for one session, or one page of the calendar that asks them of each of its sessions for one
 * person ({@see RegistrationDetailsReader::listForPerson()}). So a page of sessions costs the
 * checks as many statements as one session does, and a check for one session reads what it read before. It is
 * never kept beyond the call that made it, and nothing in it is stored.
 */
final class RegistrationCheckReads
{
    /** @var ?array<int, SessionRuleSet> What each session is and who can come, by its row key. */
    public ?array $rules = null;

    /** @var ?array<int, int> The seats taken at each session, by its row key. */
    public ?array $seatsTaken = null;

    /** @var array<int, ?RegistrationBlock> The block that holds for each person asked of, by their row key; null where none does. */
    public array $blocks = [];

    /** @var array<int, \DateTimeImmutable|false|null> Whether each person asked of is suspended now, by their row key: false where not, when it ends where it has an end, null where it holds until lifted. */
    public array $suspended = [];

    /** @var array<int, bool> Whether each person asked of is a member in good standing or in grace now, by their row key. */
    public array $members = [];

    /** @var array<int, array<int, list<Certification>>> What each session's program requires that each person asked of neither holds nor has on its way, by their row key, then by the session's. */
    public array $missing = [];

    /** @var array<int, array<int, array<int, SessionSeat>>> Of what is missing, the seat each person asked of holds in a class that grants it but meets too late to give it, by their row key, then by the event's, then by the certification's; left out where none is. */
    public array $late = [];

    /** @var ?array<int, list<Certification>> The certifications each program of the sessions refreshes, by the program's row key; a program that refreshes none is left out. */
    public ?array $refreshed = null;

    /** @var array<int, list<int>> The row keys of the certifications each person asked of holds in a state that can still be renewed, of those the programs refresh, by their row key. */
    public array $renewable = [];

    /** @var array<int, array<int, true>> The sessions each person asked of holds a registration for that is not canceled, by their row key, then by the session's. */
    public array $live = [];

    /** @var array<int, list<Person>> The guardians on record of each person asked of, by their row key; none for a person who has none or is not under 18. */
    public array $guardians = [];

    /** @var array<int, AgeOnRecord> What is on record of the age of each person asked of who has no date of birth, by their row key. */
    public array $ages = [];

    /** @var array<int, array<int, SessionWaitlistEntry>> The place not ended each person asked of holds at each session, by their row key, then by the session's. */
    public array $standing = [];

    /**
     * @param  list<Session>  $sessions  The sessions the checks are asked of.
     */
    public function __construct(public readonly array $sessions) {}

    /**
     * The row keys of the sessions.
     *
     * @return list<int>
     */
    public function sessionKeys(): array
    {
        return array_map(static fn (Session $session): int => $session->id, $this->sessions);
    }
}
