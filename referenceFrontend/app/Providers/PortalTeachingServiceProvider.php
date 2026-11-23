<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Portal\StandardRosterScreen;
use App\Support\Portal\PortalSlots;
use App\Support\Portal\RosterScreens;
use Illuminate\Support\ServiceProvider;

/**
 * Teaching (docs/design.md POR-12), whose pages stand at `/portal/teaching` (routes/web/portalTeaching.php)
 * under the page of classes, which holds what a person teaches and whose entry of the member's menu they
 * mark ({@see PortalClassesServiceProvider}): the card "Utilities" on the home, at the head of its added cards,
 * whose Orientation opens onboarding and whose Roster opens a class's roster (POR-22); and the standard
 * roster. The home holds no card of the class a person teaches. A class's roster is reached from the page of
 * classes and by Roster, and has no entry; the standard roster is its screen for the roster type
 * `standard`, and for every type that has none ({@see RosterScreens}).
 */
final class PortalTeachingServiceProvider extends ServiceProvider
{
    /** Where the Utilities card stands among the home's first cards: at their head. */
    public const int UTILITIES_POSITION = RegistrationsServiceProvider::CARD_POSITION - 2;

    /**
     * Add the Utilities card to the member's home, as a first card (above the calendar on a phone, at the top of
     * the side column on a wide screen), and the standard roster's screen.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
            $slots->addFirstCard('portal.home.utilities', self::UTILITIES_POSITION);
        });
        $this->callAfterResolving(RosterScreens::class, static function (RosterScreens $screens): void {
            $screens->add(RosterScreens::STANDARD, StandardRosterScreen::class);
        });
    }
}
