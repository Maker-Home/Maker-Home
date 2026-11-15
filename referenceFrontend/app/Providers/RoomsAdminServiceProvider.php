<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens for the rooms events are held in and the categories of event (docs/design.md
 * EVT-25, EVT-29): each listed, made, renamed and retired, in routes/web/adminRooms.php and
 * routes/web/adminEventCategories.php. The menu offers the rooms, in the group Events, to a person the
 * API says may view them, and the categories to a person it says may manage them, since anyone may
 * read the categories and only they are offered anything to do there. Each page is given what its last
 * form left ({@see FormFaults}).
 */
final class RoomsAdminServiceProvider extends ServiceProvider
{
    /** Where the rooms stand in the menu: after the events and the courses, in the group Events. */
    public const int ROOMS_POSITION = 92;

    /** Where the categories stand in the menu: after the rooms. */
    public const int CATEGORIES_POSITION = 93;

    /**
     * Add the rooms and the categories to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Rooms', 'admin.rooms.index', self::ROOMS_POSITION, PermissionKey::EventsRoomView))->in(AdminMenuGroup::Events));
            $menu->add((new AdminMenuEntry('Event categories', 'admin.eventCategories.index', self::CATEGORIES_POSITION, PermissionKey::EventsCategoryManage))->in(AdminMenuGroup::Events));
        });
    }

    /**
     * Give the rooms' and the categories' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer(['admin.rooms.*', 'admin.eventCategories.*'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
