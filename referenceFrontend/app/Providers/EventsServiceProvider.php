<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The calendar of classes and events (docs/design.md EVT-2), at `/events` (routes/web/events.php): a
 * page of the public area that a signed-in person sees in the member's layout. The public layout names it
 * in its own menu; this adds it to the member's menu, beside the home.
 */
final class EventsServiceProvider extends ServiceProvider
{
    /** Where the calendar stands in the member's menu: after the home and before the person's own pages. */
    public const int PORTAL_POSITION = 5;

    /**
     * Add the calendar to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Classes and events', 'events', self::PORTAL_POSITION));
        });
    }
}
