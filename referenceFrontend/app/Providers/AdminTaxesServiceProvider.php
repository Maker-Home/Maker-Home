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
 * The admin's tax table (docs/design.md PAY-65 to PAY-72), in routes/web/adminTaxes.php: the classes
 * with their rates, the class of each type of invoice line and of each service, and the forms that change
 * them. The menu offers Tax rates in the Money group, after the discount codes, to a person who may view
 * the table. Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminTaxesServiceProvider extends ServiceProvider
{
    /** Where the tax rates stand in the menu: in the Money group, after the discount codes. */
    public const int POSITION = 60;

    /**
     * Add the tax rates to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Tax rates', 'admin.taxes.index', self::POSITION, PermissionKey::MoneyTaxTableView))->in(AdminMenuGroup::Money));
        });
    }

    /**
     * Give the pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.taxes.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
