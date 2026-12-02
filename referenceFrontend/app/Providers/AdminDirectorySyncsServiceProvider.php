<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\DirectorySyncs\DirectorySyncList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\DirectorySyncWords;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screen of directory syncs (docs/design.md SLK-4): the Directory sync page, a directory sync's
 * page and the form that adds a directory sync, in routes/web/adminDirectorySyncs.php, with the list
 * registered so a directory sync's page steps through it. The menu offers the Directory sync page in
 * the Communications group, after the broadcasts, to a person who may view directory syncs.
 */
final class AdminDirectorySyncsServiceProvider extends ServiceProvider
{
    /** Where the Directory sync page stands in its group: after the broadcasts. */
    public const int POSITION = 86;

    /**
     * Add the Directory sync page to the menu, and its list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry(DirectorySyncWords::TITLE, 'admin.directorySyncs.index', self::POSITION, 'listDirectorySyncs'))->in(AdminMenuGroup::Communications));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(DirectorySyncList::declaration());
        });
    }

    /**
     * Give the Directory sync pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.directorySyncs.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
