<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\Session;
use App\Services\Sessions\RosterActions;
use App\Support\Portal\RosterScreen;
use App\Support\Sessions\RosterLine;

/**
 * The standard roster's screen (docs/design.md POR-12, EVT-9): the card as it is, its rows given nothing
 * more, Submit's box counting who checked in, completed and did not come, and the card's guided tour.
 */
final readonly class StandardRosterScreen implements RosterScreen
{
    /**
     * Nothing beyond the card's own row.
     *
     * @param  Session  $session  The class.
     * @param  RosterLine  $line  The person.
     * @return array{onboard: null, onboarded: false}
     */
    #[\Override]
    public function row(Session $session, RosterLine $line): array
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

    /** Mark completed is the button of a person here once the class has started. */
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
