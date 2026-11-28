<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\Metric;
use App\Http\Controllers\Admin\Money\Payments\PaymentList;
use App\Http\Controllers\Admin\Money\Payments\StuckChargeList;
use App\Http\Controllers\Admin\Money\Payments\StuckRefundList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Home\HomeNumber;
use App\Support\Admin\Home\HomeNumbers;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin's payments (docs/design.md PAY-5, PAY-10, PAY-16, PAY-24, W-15, W-123), in
 * routes/web/adminPayments.php: the list and one payment, a refund in its two steps, money given back
 * outside the system, a credit kept for its payer, and a charge settled by hand. The menu offers the
 * payments, in the Money group, to a person who may list them, and the three lists register their
 * declarations ({@see PaymentList}, {@see StuckChargeList}, {@see StuckRefundList}). The home's numbers to watch show the payments collected this month, to a person
 * who may list them. Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminPaymentsServiceProvider extends ServiceProvider
{
    /** Where the payments stand in the menu: in the Money group, after the invoices. */
    public const int POSITION = 20;

    /** Where the payments collected stand among the home's numbers to watch. */
    public const int NUMBER_POSITION = 30;

    /**
     * Add the payments to the menu, their three lists to the registered lists, and the payments collected this
     * month to the home's numbers, leading nowhere.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Payments', 'admin.payments.index', 20, 'listPayments'))->in(AdminMenuGroup::Money));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(PaymentList::declaration());
            $lists->add(StuckChargeList::declaration());
            $lists->add(StuckRefundList::declaration());
        });
        $this->callAfterResolving(HomeNumbers::class, static function (HomeNumbers $numbers): void {
            $numbers->add(new HomeNumber(
                'paymentsCollected',
                self::NUMBER_POSITION,
                ['listPayments'],
                'paymentsCollected',
                static fn (Metric $collected): string => 'This month',
            ));
        });
    }

    /**
     * Give the payments' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.payments.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
