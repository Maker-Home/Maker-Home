<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Portal\PaymentProblems;
use App\Support\Portal\PortalSlots;
use Illuminate\Support\ServiceProvider;

/**
 * A payment problem (docs/design.md PAY-23, POR-6), as the banner at the top of every portal page, first
 * among the banners: each payment of the person's that failed and is still due, with Pay now, which leads
 * to the Billing page, until it is paid. The banner reads the person's open cases itself, in one call a
 * page ({@see PaymentProblems}), and draws nothing where none is open or the read fails. The offline page
 * draws no banner, and the pay link's pages are not portal pages.
 */
final class PortalPaymentProblemServiceProvider extends ServiceProvider
{
    /** Where the banner stands among the banners: first. */
    public const int BANNER_POSITION = 0;

    /**
     * Bind the banner's reader for the request, so the instance the banner takes is the one the home asked,
     * and add the banner to every portal page.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->scoped(PaymentProblems::class);
        $this->callAfterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
            $slots->addBanner('portal.paymentProblem.banner', self::BANNER_POSITION, PaymentProblems::class);
        });
    }
}
