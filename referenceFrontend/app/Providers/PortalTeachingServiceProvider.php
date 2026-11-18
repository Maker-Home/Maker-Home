<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Portal\TeachingClasses;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\Portal\PortalSlots;
use Illuminate\Support\ServiceProvider;

/**
 * Teaching (docs/design.md POR-12), at `/portal/teaching` (routes/web/portalTeaching.php), as an entry of
 * the member's menu along the bar, right after My registrations, and the card "Teaching" on the home,
 * above "Yours". The entry is offered to a person who teaches a class that counts now, or who may schedule
 * one ({@see TeachingClasses::offered()}), and the card only to one who teaches, as the read of who is
 * calling says, which every portal page reads ({@see TeachingClasses::teaches()}). A class's roster is
 * reached from the list and from the card, and has no entry.
 */
final class PortalTeachingServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: right after My registrations. */
    public const int PORTAL_POSITION = RegistrationsServiceProvider::PORTAL_POSITION + 1;

    /** Where the card stands among the home's cards: just above "Yours". */
    public const int CARD_POSITION = RegistrationsServiceProvider::CARD_POSITION - 1;

    /**
     * Add the page to the member's menu and the card to their home.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Teaching', 'portal.teaching', self::PORTAL_POSITION, TeachingClasses::offered(...)));
        });
        $this->callAfterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
            $slots->addCard('portal.teaching.homeCard', self::CARD_POSITION);
        });
    }
}
