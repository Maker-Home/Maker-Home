<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin's follow-up of failed payments and of requests to save a payment method (docs/design.md
 * PAY-21 to PAY-26, PAY-35, ADM-12, PAY-49, MIG-5), in routes/web/adminRecovery.php: the payments board,
 * one case of a failed payment with its messages and notes, a contact logged, a reminder, a hold and its
 * release, closed with a reason, and the requests to save a payment method, started and reminded. A
 * person's cases are on their account page, and the queue of payments to recover leads to a case's page.
 * The Payments page leads to both, for a person who may list them. Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminRecoveryServiceProvider extends ServiceProvider
{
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
