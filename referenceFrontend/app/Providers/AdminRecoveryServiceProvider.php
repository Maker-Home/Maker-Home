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
 * The admin's follow-up of failed payments and of requests to save a payment method (docs/design.md
 * PAY-21 to PAY-26, PAY-49, MIG-5), in routes/web/adminRecovery.php: one case of a failed payment, closed
 * with a reason, and the requests to save a payment method, started and reminded. A person's cases are on
 * their account page, and the queue of payments to recover leads to a case's page. The menu offers the
 * requests in the Money group, after the tax rates, to a person who may list them. Each page is given
 * what its last form left ({@see FormFaults}).
 */
final class AdminRecoveryServiceProvider extends ServiceProvider
{
    /** Where the requests to save a payment method stand in the menu: in the Money group, last. */
    public const int POSITION = 70;

    /**
     * Add the requests to save a payment method to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Payment method requests', 'admin.methodRequests.index', self::POSITION, PermissionKey::MoneyRecoveryList))->in(AdminMenuGroup::Money));
        });
    }

    /**
     * Give the pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.recovery.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
