<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * A person's account on the admin's money screens (docs/design.md PAY-5, PAY-41), in
 * routes/web/adminAccounts.php: what they owe and have in credit, and their credit paid out in two
 * steps. It has no menu entry of its own: a person's page leads to it. Each page is given what its last
 * form left ({@see FormFaults}).
 */
final class AdminAccountsServiceProvider extends ServiceProvider
{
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
