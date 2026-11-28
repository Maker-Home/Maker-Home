<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Money\Accounts\PayoutOrderList;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * A person's account on the admin's money screens (docs/design.md PAY-5, PAY-41), in
 * routes/web/adminAccounts.php: what they owe and have in credit, and their credit paid out in two
 * steps. It has no menu entry of its own: a person's page leads to it. The list of the person's orders to pay
 * credit out, on the account, registers its declaration ({@see PayoutOrderList}). Each page is given what its
 * last form left ({@see FormFaults}).
 */
final class AdminAccountsServiceProvider extends ServiceProvider
{
    /**
     * Add the list of a person's orders to pay credit out to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(PayoutOrderList::declaration());
        });
    }

    /**
     * Give the account's pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.accounts.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
