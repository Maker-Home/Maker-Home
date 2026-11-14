<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Services\Ledger\CreditPayoutOrderPathResolver;
use App\Services\Ledger\InvoicePathResolver;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\LedgerReferenceHolder;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Ledger\PaymentPathResolver;
use App\Services\SignInPages\FreshProofWords;
use App\Support\Api\PathRecords;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The ledger part (docs/design.md PAY-5, PAY-12, PAY-13, PAY-16, PAY-19, PAY-41, PAY-42, P7): invoices,
 * payments, refunds, credits and payouts of credit, written by {@see Ledger} alone and read through
 * {@see LedgerReader}, every figure derived from the rows when asked.
 *
 * It binds the writer, the reader and the registry of what follows a paid line; resolves the path
 * parameters `invoiceId`, `paymentId` and `creditPayoutOrderId`; registers its holder of references to
 * people for a merge; declares its three notices; and gives the fresh proof's page the words of a payout
 * order, its amount and its payer, so the person proving knows what they confirm (SEC-59).
 */
final class LedgerServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PaidLineHandlers::class);
        $this->app->singleton(LedgerReader::class);
        $this->app->singleton(Ledger::class);
        $this->app->singleton(LedgerNotices::class);
    }

    /**
     * Resolve the part's path parameters, and register its holder, its notices and its words for a proof.
     */
    public function boot(): void
    {
        $paths = $this->app->make(PathRecords::class);
        $paths->register('invoiceId', fn (): PathRecordResolver => $this->app->make(InvoicePathResolver::class));
        $paths->register('paymentId', fn (): PathRecordResolver => $this->app->make(PaymentPathResolver::class));
        $paths->register('creditPayoutOrderId', fn (): PathRecordResolver => $this->app->make(CreditPayoutOrderPathResolver::class));

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(LedgerReferenceHolder::class));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (LedgerNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(FreshProofWords::class)->describe('creditPayoutOrderId', fn (string $orderId): ?string => $this->app->make(LedgerReader::class)->payoutWords($orderId));
    }
}
