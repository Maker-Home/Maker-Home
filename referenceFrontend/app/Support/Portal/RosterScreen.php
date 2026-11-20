<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\Support\Events\RosterLine;

/**
 * The screen of one roster type (docs/design.md EVT-1, POR-12): how the class's page for its instructor
 * draws the class's people, under the card's own top. Each screen is added to {@see RosterScreens} under
 * its type's key by the part that owns it. The groups, the rows of the kit and every press are the card's
 * own; a screen says what a row gives beyond them, how Submit attendance's box counts, whether Mark
 * completed is offered, and whether the card's guided tour is offered.
 */
interface RosterScreen
{
    /**
     * What one row is given beyond the card's own: `onboard`, the row's link to the person's steps of
     * onboarding, with whether the person may open them and whether they are onboarded, or null for none;
     * and `onboarded`, whether the row's line says the person is onboarded.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting the page shows.
     * @param  RosterLine  $line  The person.
     * @return array{onboard: ?array{href: string, permitted: bool, onboarded: bool}, onboarded: bool}
     */
    public function row(CalendarEvent $event, CalendarMeeting $meeting, RosterLine $line): array;

    /**
     * The words of Submit attendance's box, which count what is about to be submitted.
     *
     * @param  list<RosterLine>  $lines  The roster.
     */
    public function counts(array $lines): string;

    /** Whether a person here is offered Mark completed, where the class grants a certification. */
    public function offersCompletion(): bool;

    /** Whether the page offers the card's guided tour, which is written for the standard roster. */
    public function offersTour(): bool;
}
