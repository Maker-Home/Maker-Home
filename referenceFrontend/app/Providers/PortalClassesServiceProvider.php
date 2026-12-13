<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member's pages of classes (docs/design.md EVT-17, POR-8): the page at `/portal/classes`
 * (routes/web/portalClasses.php), as an entry of the member's menu for every person signed in, just
 * before their registrations. The page holds what a person teaches (POR-12), so the entry is marked on
 * every page of teaching too, those under `/portal/teaching` (routes/web/portalTeaching.php).
 */
final class PortalClassesServiceProvider extends ServiceProvider
{
    /** Where the page stands in the member's menu: just before the person's registrations. */
    public const int PORTAL_POSITION = RegistrationsServiceProvider::PORTAL_POSITION - 1;

    /**
     * Add the page to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('Events/Classes', 'portal.classes', self::PORTAL_POSITION, alsoMarks: ['portal.teaching']));
        });
    }
}
