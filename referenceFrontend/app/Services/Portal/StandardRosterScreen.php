<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\Services\Events\RosterActions;
use App\Support\Events\RosterLine;
use App\Support\Portal\RosterScreen;

/**
 * The standard roster's screen (docs/design.md POR-12, EVT-9): the card as it is, its rows given nothing
 * more, Submit's box counting who checked in, completed and did not come, and the card's guided tour.
 */
final readonly class StandardRosterScreen implements RosterScreen
{
    /**
     * Nothing beyond the card's own row.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting the page shows.
     * @param  RosterLine  $line  The person.
     * @return array{onboard: null, onboarded: false}
     */
    #[\Override]
    public function row(CalendarEvent $event, CalendarMeeting $meeting, RosterLine $line): array
    {
        return ['onboard' => null, 'onboarded' => false];
    }

    /**
     * The card's own words ({@see RosterActions::counts()}).
     *
     * @param  list<RosterLine>  $lines  The roster.
     */
    #[\Override]
    public function counts(array $lines): string
    {
        return RosterActions::counts($lines);
    }

    /** Mark completed is the button of a person here once the last meeting has started. */
    #[\Override]
    public function offersCompletion(): bool
    {
        return true;
    }

    /** The card's guided tour is written for this screen. */
    #[\Override]
    public function offersTour(): bool
    {
        return true;
    }
}
