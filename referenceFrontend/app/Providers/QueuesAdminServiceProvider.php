<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Queues\QueueItemsList;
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
 * The admin screens' queues (docs/design.md QUE-2, QUE-3): a queue's items and their forms, and the
 * queues' settings, in routes/web/adminQueues.php. A queue's items are opened from the admin home, which
 * lists the queues the person works; the menu offers the queues' settings to a person who may manage
 * them, and a queue's items register their list's declaration (ADM-1). Each page is given what its
 * last form left ({@see FormFaults}).
 */
final class QueuesAdminServiceProvider extends ServiceProvider
{
    /** Where the queues' settings stand in the menu. */
    public const int MENU_POSITION = 10;

    /**
     * Add the queues' settings to the menu, and register the list of a queue's items.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Needs Attention lists', 'admin.queues.index', 100, 'readQueue'))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(QueueItemsList::declaration());
        });
    }

    /**
     * Give the queue pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.queues.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
