<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Portal\Classes\ShowClasses;
use App\Http\Controllers\Portal\Teaching\ShowTeaching;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use Illuminate\Support\ServiceProvider;

/**
 * The member's pages of classes and of teaching (docs/design.md EVT-17, POR-8, POR-12), each an entry of the
 * member's menu for every person signed in, just before their registrations: Classes, the page at
 * `/portal/classes` (routes/web/portalClasses.php), which a program's own page marks too, and right after it Teaching, the page at
 * `/portal/teaching` (routes/web/portalTeaching.php), which every page under `/portal/teaching` marks.
 */
final class PortalClassesServiceProvider extends ServiceProvider
{
    /** Where Classes stands in the member's menu: just before Teaching and the person's registrations. */
    public const int PORTAL_POSITION = RegistrationsServiceProvider::PORTAL_POSITION - 2;

    /** Where Teaching stands in the member's menu: right after Classes, just before the person's registrations. */
    public const int TEACHING_POSITION = RegistrationsServiceProvider::PORTAL_POSITION - 1;

    /**
     * Add the two pages to the member's menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry(ShowClasses::TITLE, 'portal.classes', self::PORTAL_POSITION, alsoMarks: ['public.classes']));
            $menu->add(new PortalMenuEntry(ShowTeaching::TITLE, 'portal.teaching', self::TEACHING_POSITION));
        });
    }
}
