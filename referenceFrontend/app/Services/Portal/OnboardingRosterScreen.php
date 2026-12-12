<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\Services\Admin\CurrentPerson;
use App\Support\Events\RosterLine;
use App\Support\Portal\OnboardingFrom;
use App\Support\Portal\OnboardingPermissions;
use App\Support\Portal\RosterScreen;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The Onboarding screen (docs/design.md MEM-22, POR-12, EVT-9): a class of an Onboarding course drawn as
 * the onboarding tool's rows, under the card's own top. A person not here yet has the line "Onboarded"
 * where they are; a person here has Onboard, the link to their page of steps opened from this class
 * (`class` and `meeting` in its address, so it leads back), or the quiet Open in its place once they are
 * onboarded. Onboard and Open ask what Orientation in the home's Utilities card asks, any of the permissions the steps act
 * with ({@see OnboardingPermissions}), read from who is calling, and are drawn disabled for anyone else.
 * The page draws no Mark completed: the steps' last grants what the course grants. Whether a person is onboarded is the roster's own answer
 * (`courseCompleted`); where the server does not show it, no row says it and no
 * button changes. Submit's box reads "{n} here, {n} did not come, {n} onboarded.", the last only where
 * the server shows it. The card's guided tour is not offered.
 */
final readonly class OnboardingRosterScreen implements RosterScreen
{
    /**
     * @param  CurrentPerson  $caller  What the person may do.
     * @param  UrlGenerator  $urls  The page's routes.
     */
    public function __construct(
        private CurrentPerson $caller,
        private UrlGenerator $urls,
    ) {}

    /**
     * The line's "Onboarded", and for a person here, Onboard or Open.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting the page shows, which the person's page leads back to.
     * @param  RosterLine  $line  The person.
     * @return array{onboard: ?array{href: string, permitted: bool, onboarded: bool}, onboarded: bool}
     */
    #[\Override]
    public function row(CalendarEvent $event, CalendarMeeting $meeting, RosterLine $line): array
    {
        $onboarded = $line->onboarded === true;
        $onboard = $line->checkedInAt === null || $line->personId === null ? null : [
            'href' => $this->urls->route('portal.onboarding.person', [
                'personId' => $line->personId,
                OnboardingFrom::CLASS_ => $event->id,
                OnboardingFrom::MEETING => $meeting->id,
            ]),
            'permitted' => OnboardingPermissions::canCallAny($this->caller),
            'onboarded' => $onboarded,
        ];

        return ['onboard' => $onboard, 'onboarded' => $onboarded];
    }

    /**
     * "{n} here, {n} did not come, {n} onboarded.": here counts whoever checked in at any meeting, and
     * onboarded is said only where the server shows it for anyone.
     *
     * @param  list<RosterLine>  $lines  The roster.
     */
    #[\Override]
    public function counts(array $lines): string
    {
        $here = count(array_filter($lines, static fn (RosterLine $line): bool => $line->attended));
        $shown = array_filter($lines, static fn (RosterLine $line): bool => $line->onboarded !== null);
        $onboarded = count(array_filter($shown, static fn (RosterLine $line): bool => $line->onboarded === true));

        return $here.' here, '.(count($lines) - $here).' did not come'.($shown === [] ? '' : ', '.$onboarded.' onboarded').'.';
    }

    /** Completing is the grant of the steps' last, so the page draws no Mark completed. */
    #[\Override]
    public function offersCompletion(): bool
    {
        return false;
    }

    /** The card's guided tour is written for the standard roster alone. */
    #[\Override]
    public function offersTour(): bool
    {
        return false;
    }
}
