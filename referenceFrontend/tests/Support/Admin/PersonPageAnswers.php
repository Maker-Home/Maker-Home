<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Tests\Support\RequirementAnswers;

/**
 * The reads an admin's page of a person makes for its sections beyond the Overview, each answered with
 * nothing to show, for a test of one section or card of the page: the page reads every section the caller
 * may open (App\Support\Admin\PersonSections), and a test scripts what its own section shows and gives the
 * rest these, each where nothing else is scripted for it. Billing's account is answered with nothing
 * billed and its five lists empty; Access, Registrations and Activity with empty lists; and what entering
 * requires, nothing, which the Getting started card's orientation line reads; the Details section's note, none;
 * and the Violations section's list, empty, with the two thresholds. The Overview's
 * items are among them, since Billing reads the same list, and its sign-ins and tokens. A test that holds which reads are made scripts
 * them itself.
 */
final class PersonPageAnswers
{
    /**
     * Each read and its answer, as the path it is sent to, the status and the body.
     *
     * @param  string  $personId  The person the page shows.
     * @return list<array{0: string, 1: int, 2: array<string, mixed>}>
     */
    public static function emptySections(string $personId): array
    {
        $person = '/api/v1/people/'.$personId;
        $empty = ContractAnswers::list([]);

        return [
            [$person.'/account', 200, [...MoneyAnswers::account(), 'personId' => $personId]],
            [$person.'/paymentMethods', 200, $empty],
            [$person.'/recurringItems', 200, $empty],
            [$person.'/invoices', 200, $empty],
            [$person.'/payments', 200, $empty],
            [$person.'/recoveryCases', 200, $empty],
            [$person.'/signInSessions', 200, $empty],
            [$person.'/personalTokens', 200, $empty],
            [$person.'/certificationHoldings', 200, $empty],
            [$person.'/accessCards', 200, $empty],
            [$person.'/badgeEnrollments', 200, $empty],
            [$person.'/eventRegistrations', 200, $empty],
            [$person.'/noShows', 200, $empty],
            ['/api/v1/registrationBlocks', 200, $empty],
            [$person.'/activity', 200, [...$empty, 'offeredTypes' => [], 'waitingOnReauthentication' => []]],
            [$person.'/requirements', 200, RequirementAnswers::list($personId, [], [])],
            [$person.'/note', 200, ['personId' => $personId, 'etag' => '"r6f1ed002ab5595859014ebf0951522d9"', 'text' => null, 'updatedAt' => null]],
            [$person.'/violations', 200, $empty],
            ['/api/v1/settings/violationSuspendAtPoints', 200, ViolationAnswers::setting('violationSuspendAtPoints', 2)],
            ['/api/v1/settings/violationEndAtPoints', 200, ViolationAnswers::setting('violationEndAtPoints', 3)],
            [$person.'/accountingPayees', 200, $empty],
            ['/api/v1/accountingPostings', 200, $empty],
            ['/api/v1/plugins', 200, $empty],
        ];
    }

    /**
     * One section of a drawn page of a person, from its own opening to the next section's, the At a glance
     * column's or the page's
     * end, so a test reads what that section draws and nothing of another's.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The section's id (App\Support\Admin\PersonSections).
     */
    public static function section(string $html, string $id): string
    {
        $start = strpos($html, '<section class="mh-record-section" id="'.$id.'"');
        if ($start === false) {
            return '';
        }
        $ends = array_filter([strpos($html, '<section class="mh-record-section"', $start + 1), strpos($html, '<aside class="mh-record-aside"', $start + 1)], is_int(...));
        $next = $ends === [] ? false : min($ends);

        return $next === false ? substr($html, $start) : substr($html, $start, $next - $start);
    }
}
