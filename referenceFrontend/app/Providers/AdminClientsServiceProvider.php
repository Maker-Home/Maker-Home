<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Clients\AppList;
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
 * The admin screens for clients: their menu entry, offered to a person the API says may view
 * the clients (docs/design.md API-14), and the list of apps as it declares itself ({@see AppList}). An app's
 * page is given what its last form left ({@see FormFaults}). The routes are routes/web/adminClients.php, which the application
 * loads with every route file.
 */
final class AdminClientsServiceProvider extends ServiceProvider
{
    /** Where the clients stand in the menu. */
    public const int POSITION = 64;

    /**
     * Add the menu entry, and register the list.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Apps', 'admin.clients.index', 30, 'listClients'))->in(AdminMenuGroup::Developer));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(AppList::declaration());
        });
    }

    /**
     * Give an app's page what its last form left.
     */
    public function boot(): void
    {
        View::composer('admin.clients.show', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
