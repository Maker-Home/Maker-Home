<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Portal\StandardRosterScreen;
use App\Services\Portal\TeachingClasses;
use App\Support\Portal\PortalSlots;
use App\Support\Portal\RosterScreens;
use Illuminate\Support\ServiceProvider;

/**
 * Teaching (docs/design.md POR-12), whose pages stand at `/portal/teaching` (routes/web/portalTeaching.php)
 * under the page of classes, which holds what a person teaches and whose entry of the member's menu they
 * mark ({@see PortalClassesServiceProvider}): the card "Teaching" on the home, above "Yours", and the
 * standard roster. The card is drawn only for one who teaches, as the read of who is calling says, which
 * every portal page reads ({@see TeachingClasses::teaches()}). A class's roster is reached from the page of
 * classes and from the card, and has no entry; the standard roster is its screen for the roster type
 * `standard`, and for every type that has none ({@see RosterScreens}).
 */
final class PortalTeachingServiceProvider extends ServiceProvider
{
    /** Where the card stands among the home's cards: just above "Yours". */
    public const int CARD_POSITION = RegistrationsServiceProvider::CARD_POSITION - 1;

    /**
     * Add the card to the member's home, and the standard roster's screen.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
            $slots->addCard('portal.teaching.homeCard', self::CARD_POSITION);
        });
        $this->callAfterResolving(RosterScreens::class, static function (RosterScreens $screens): void {
            $screens->add(RosterScreens::STANDARD, StandardRosterScreen::class);
        });
    }
}
