<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Money\Invoices\InvoiceList;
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
 * The admin's invoices (docs/design.md PAY-5, PAY-12, PAY-19, ADM-1, W-15), in
 * routes/web/adminInvoices.php: the list and one invoice, an invoice raised by hand and charged, a line
 * adjusted and a payment made outside recorded. The menu offers the invoices, first in the Money group,
 * to a person who may list them, and the list registers its declaration ({@see InvoiceList}). Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminInvoicesServiceProvider extends ServiceProvider
{
    /** Where the invoices stand in the menu: first in the Money group. */
    public const int POSITION = 10;

    /**
     * Add the invoices to the menu, and their list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Invoices', 'admin.invoices.index', 10, PermissionKey::MoneyInvoiceView))->in(AdminMenuGroup::Money));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(InvoiceList::declaration());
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
