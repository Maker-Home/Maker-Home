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
 * The admin's billing (docs/design.md PAY-6, PAY-33, MIG-27, R636), in routes/web/adminBilling.php:
 * the billing runs, the upcoming renewals and one payer's renewals. The menu offers Billing runs and
 * Upcoming renewals in the Money group, after the disputes, to a person who may view billing. Each page
 * is given what its last form left ({@see FormFaults}).
 */
final class AdminBillingServiceProvider extends ServiceProvider
{
    /** Where the billing runs stand in the menu: in the Money group, after the disputes. */
    public const int POSITION = 40;

    /**
     * Add the billing runs and the upcoming renewals to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Billing runs', 'admin.billing.runs', self::POSITION, PermissionKey::MoneyBillingView))->in(AdminMenuGroup::Money));
            $menu->add((new AdminMenuEntry('Upcoming renewals', 'admin.billing.renewals', self::POSITION + 1, PermissionKey::MoneyBillingView))->in(AdminMenuGroup::Money));
        });
    }

    /**
     * Give the pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.billing.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
