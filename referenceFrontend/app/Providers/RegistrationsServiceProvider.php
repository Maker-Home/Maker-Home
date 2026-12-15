<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Portal\Registrations\RegistrationsList;
use App\Http\Controllers\Portal\Registrations\RegistrationsReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\Portal\PortalSlots;
use Illuminate\Support\ServiceProvider;

/**
 * A person's registrations for sessions (docs/design.md POR-8, EVT-3): their page of registrations at
 * `/portal/registrations` (routes/web/portalRegistrations.php), as an entry of the member's menu after
 * the calendar, and the card "Yours" on their home with the next two. The lists of My registrations and of
 * a child's registrations register their declarations (ADM-1).
 */
final class RegistrationsServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: right after the calendar. */
    public const int PORTAL_POSITION = 6;

    /** Where the card "Yours" stands among the home's cards: first beside the calendar, under the month. */
    public const int CARD_POSITION = 5;

    /**
     * Bind the card's reader for the request, so the instance the card takes is the one the home asked, and
     * add the page to the member's menu and the card to their home, and register the lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->scoped(RegistrationsReader::class);
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('My registrations', 'portal.registrations', self::PORTAL_POSITION));
        });
        $this->callAfterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
            $slots->addCard('portal.registrations.card', self::CARD_POSITION, RegistrationsReader::class);
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(RegistrationsList::declaration());
            $lists->add(RegistrationsList::child());
        });
    }
}
