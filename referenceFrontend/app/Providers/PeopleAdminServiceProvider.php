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
 * The admin screens' people (docs/design.md ADM-1, ADM-2, MEM-10, MEM-14): the list of people, a new
 * person, a person's page with its forms, and merging two records, in routes/web/adminPeople.php. The
 * menu offers the list to a person who may list people. Each page is given what its last form left
 * ({@see FormFaults}).
 */
final class PeopleAdminServiceProvider extends ServiceProvider
{
    /** Where the list of people stands in the menu. */
    public const int MENU_POSITION = 20;

    /**
     * Add the list of people to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('People', 'admin.people.index', self::MENU_POSITION, PermissionKey::MembersPersonList))->in(AdminMenuGroup::People));
        });
    }

    /**
     * Give the people pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.people.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
