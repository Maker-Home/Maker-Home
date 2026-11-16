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
 * The admin's invoices (docs/design.md PAY-5, PAY-12, PAY-19, ADM-1, W-15), in
 * routes/web/adminInvoices.php: the list and one invoice, an invoice raised by hand and charged, a line
 * adjusted and a payment made outside recorded. The menu offers the invoices, first in the Money group,
 * to a person who may list them. Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminInvoicesServiceProvider extends ServiceProvider
{
    /** Where the invoices stand in the menu: first in the Money group. */
    public const int POSITION = 10;

    /**
     * Add the invoices to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Invoices', 'admin.invoices.index', self::POSITION, PermissionKey::MoneyInvoiceList))->in(AdminMenuGroup::Money));
        });
    }

    /**
     * Give the invoices' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.invoices.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
