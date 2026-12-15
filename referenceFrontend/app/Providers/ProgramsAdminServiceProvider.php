<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Programs\ProgramList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens for programs (docs/design.md EVT-1, AGE-4, ADM-1): the programs listed, made, read,
 * changed, with who can come, and retired, in routes/web/adminPrograms.php. Programs is an entry of the
 * group Events, after the sessions and their categories: every program, offered to a person the API says may see programs, whose
 * pages, a program's own and its editing, stand under it; and adding one, offered to a person who may
 * manage programs. The list registers its declaration ({@see ProgramList}), so its bar is drawn from it.
 * Each page is given what its last form left ({@see FormFaults}).
 */
final class ProgramsAdminServiceProvider extends ServiceProvider
{
    /** Where Programs stands in the Events group: after the sessions and their categories. */
    public const int POSITION = 20;

    /**
     * Add Programs to the menu, and the list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Programs', 'admin.programs.index', self::POSITION, 'readProgramNeighbors'))->in(AdminMenuGroup::ProgramsAndSessions));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ProgramList::declaration());
        });
    }

    /**
     * Give the program pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.programs.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
