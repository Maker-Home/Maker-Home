<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens for the categories of session (docs/design.md EVT-29): each listed, made, renamed and
 * retired, in routes/web/adminCategories.php. The menu offers the categories, in the group Events,
 * to every admin, since its read, listCategories, answers anyone: as every entry, it is enabled
 * exactly where the page's read answers, and the page draws New, Rename and Delete disabled for a person
 * who may not call theirs. Each page is given what its last form left ({@see FormFaults}).
 */
final class CategoriesAdminServiceProvider extends ServiceProvider
{
    /** Where the categories stand in the menu: after the sessions, in the group Events. */
    public const int CATEGORIES_POSITION = 12;

    /**
     * Add the categories to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Categories', 'admin.categories.index', self::CATEGORIES_POSITION, 'listCategories'))->in(AdminMenuGroup::ProgramsAndSessions));
        });
    }

    /**
     * Give the categories' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer(['admin.categories.*'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
