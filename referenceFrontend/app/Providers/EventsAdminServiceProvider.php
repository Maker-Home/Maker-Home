<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Home\HomeShortcut;
use App\Support\Admin\Home\HomeShortcuts;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens for events (docs/design.md ADM-1, W-39, W-54), in routes/web/adminEvents.php: the
 * menu entry Events, first in the group Events, offered to a person the API says may see every event
 * (`events.event.viewAll`). Each page is given what its last form left ({@see FormFaults}).
 */
final class EventsAdminServiceProvider extends ServiceProvider
{
    /** Where Events stands in the menu: first of its group, ahead of the rooms, categories and courses. */
    public const int POSITION = 1;

    /**
     * Add the menu entry, and today's events and a new event to the home's shortcuts.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Events', 'admin.events.index', self::POSITION, PermissionKey::EventsEventViewAll))->in(AdminMenuGroup::Events));
        });
        $this->callAfterResolving(HomeShortcuts::class, static function (HomeShortcuts $shortcuts): void {
            $shortcuts->add(new HomeShortcut('Today\'s classes', 'admin.events.index', 30, PermissionKey::EventsEventViewAll, 'calendar-event', static fn (string $today): array => ['from' => $today, 'until' => $today]));
            $shortcuts->add(new HomeShortcut('Add an event', 'admin.events.new', 40, PermissionKey::EventsEventManage, 'calendar-event'));
        });
    }

    /**
     * Give the event pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.events.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
