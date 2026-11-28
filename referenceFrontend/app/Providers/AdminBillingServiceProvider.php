<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Money\Billing\BillingRunList;
use App\Http\Controllers\Admin\Money\Billing\PayerBillingReader;
use App\Http\Controllers\Admin\Money\Billing\UpcomingRenewalList;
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
 * The admin's billing (docs/design.md PAY-6, PAY-33, MIG-27, R636), in routes/web/adminBilling.php:
 * the billing runs, the upcoming renewals and one payer's renewals. The menu offers Billing runs and
 * Upcoming renewals in the Money group, after the disputes, to a person who may view billing. The two
 * lists register their declarations ({@see UpcomingRenewalList}, {@see BillingRunList}), so their bars are
 * drawn from them. Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminBillingServiceProvider extends ServiceProvider
{
    /** Where the billing runs stand in the menu: in the Money group, after the disputes. */
    public const int POSITION = 40;

    /**
     * Add Billing to the menu: it opens the upcoming renewals, which lead to the billing runs. Add both
     * lists to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        // The reader of a payer's Billing section is bound for the request, so each round reads what the one before asked.
        $this->app->scoped(PayerBillingReader::class);
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Billing', 'admin.billing.renewals', 40, 'listUpcomingRenewals'))->in(AdminMenuGroup::Money));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(UpcomingRenewalList::declaration());
            $lists->add(BillingRunList::declaration());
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
