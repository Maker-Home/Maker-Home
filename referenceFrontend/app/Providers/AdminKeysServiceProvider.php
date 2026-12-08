<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Keys\IntegrationKeyList;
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
 * The admin screens for integration keys: their menu entry, offered to a person the API says may view
 * the keys (docs/design.md API-22, PRM-12), and the list of keys among the registered lists
 * ({@see IntegrationKeyList}). The list's page, a key's page and the new key's page are given what their last form left
 * ({@see FormFaults}): a refusal of a saved view's form, of a key's Save or of Create. The routes are routes/web/adminKeys.php, which the
 * application loads with every route file.
 */
final class AdminKeysServiceProvider extends ServiceProvider
{
    /** Where the keys stand in the menu. */
    public const int POSITION = 62;

    /**
     * Add the menu entry, and the list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('API keys', 'admin.keys.index', 20, 'listIntegrationKeys'))->in(AdminMenuGroup::Developer));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(IntegrationKeyList::declaration());
        });
    }

    /**
     * Give the list's page, a key's page and the new key's page what their last form left.
     */
    public function boot(): void
    {
        View::composer(['admin.keys.index', 'admin.keys.show', 'admin.keys.new'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
