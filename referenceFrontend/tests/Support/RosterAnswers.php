<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A session's roster as listSessionRegistrations, and the read of a session that includes it, answer it
 * (docs/design.md POR-12, EVT-9): each person's row carries their check-in, the record the class's check-ins list,
 * or null before they arrive. For the tests that script the roster and its check-ins apart, and give them as one.
 */
final class RosterAnswers
{
    /**
     * The rows, each given the check-in of its registration among some, by `registrationId`; a row none names
     * keeps what it carries.
     *
     * @param  list<array<string, mixed>>  $registrants  The roster's rows, as the test scripted them.
     * @param  list<array<string, mixed>>  $checkIns  The check-ins.
     * @return list<array<string, mixed>>
     */
    public static function withCheckIns(array $registrants, array $checkIns): array
    {
        $byRegistration = [];
        foreach ($checkIns as $checkIn) {
            $byRegistration[$checkIn['registrationId']] = $checkIn;
        }

        return array_map(static fn (array $registrant): array => [...$registrant, 'checkIn' => $byRegistration[$registrant['id']] ?? $registrant['checkIn'] ?? null], $registrants);
    }
}
