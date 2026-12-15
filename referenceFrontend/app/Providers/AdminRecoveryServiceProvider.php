<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Money\Recovery\RecoveryCaseList;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin's follow-up of failed payments (docs/design.md PAY-21 to PAY-26, PAY-35, ADM-12), in
 * routes/web/adminRecovery.php: the payments board, one case of a failed payment with its messages and
 * notes, a contact logged, a reminder, a hold and its release, and closed with a reason. A person's cases
 * are on the Billing tab of their page, and the list of payments to recover leads to a case's page. The Payments
 * page leads to the payments board, for a person who may list the cases. The board registers its list's
 * declaration ({@see RecoveryCaseList}), so its bar is drawn from it. Each page is given what its last
 * form left ({@see FormFaults}).
 */
final class AdminRecoveryServiceProvider extends ServiceProvider
{
    /**
     * Add the payments board to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(RecoveryCaseList::declaration());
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
