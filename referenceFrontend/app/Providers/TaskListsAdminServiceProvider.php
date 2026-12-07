<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\TaskLists\TasksList;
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
 * The admin screens' task lists (docs/design.md QUE-2, QUE-3): a task list's tasks and their forms, and the
 * task lists' settings, in routes/web/adminTaskLists.php. A task list's tasks are opened from the admin home, which
 * lists the task lists the person works; the menu offers the task lists' settings to a person who may manage
 * them, and a task list's tasks register their list's declaration (ADM-1). Each page is given what its
 * last form left ({@see FormFaults}).
 */
final class TaskListsAdminServiceProvider extends ServiceProvider
{
    /** Where the task lists' settings stand in the menu. */
    public const int MENU_POSITION = 10;

    /**
     * Add the task lists' settings to the menu, and register the list of a task list's tasks.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Task lists', 'admin.taskLists.index', 100, 'readTaskList'))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(TasksList::declaration());
        });
    }

    /**
     * Give the task list pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.taskLists.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
