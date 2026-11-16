<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Ledger\InvoiceLineType;
use App\Services\Pricing\DiscountCodeClaimPathResolver;
use App\Services\Pricing\DiscountCodePathResolver;
use App\Services\Pricing\DiscountCodeRule;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Pricing\LineTypePathResolver;
use App\Services\Pricing\PlanQuotes;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TableTaxRule;
use App\Services\Pricing\TaxClassPathResolver;
use App\Services\Pricing\TaxTable;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Ledger\DueItem;
use App\Support\People\PersonReferenceHolders;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Pricing\PricingRules;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The pricing part (docs/design.md PAY-17, PAY-65 to PAY-72, INT-10, D95, D103): the tax table, discount
 * codes and their uses, and the price quote.
 *
 * It fulfils the seam {@see PriceQuotes} with its own quote, bound with `singleton()` so it replaces the
 * refusing default whichever service provider runs first. The rules run in the order given here: the
 * discount code, then the tax table. It registers a membership plan in {@see QuotableThings}, which the
 * parts that sell other things add to; holds {@see ClaimingOrders}, where each part that claims codes
 * registers how its type of order answers whether an order is live; resolves and declares the path
 * parameters `discountCodeId`, `discountCodeClaimId`, `taxClassKey` and `lineType`; and registers its
 * holder of references to people for a merge.
 */
final class PricingServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, its rules and its quote.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(TaxTable::class);
        $this->app->singleton(DiscountCodes::class);
        $this->app->singleton(DiscountRedemptions::class);
        $this->app->singleton(QuotableThings::class);
        $this->app->singleton(ClaimingOrders::class);
        $this->app->singleton(PricingRules::class, static fn (Application $app): PricingRules => new PricingRules(
            [$app->make(DiscountCodeRule::class)],
            [$app->make(TableTaxRule::class)],
        ));
        $this->app->singleton(PriceQuotes::class, PricingQuotes::class);
    }

    /**
     * Register the plan as a thing to quote, the part's path parameters and its holder of references.
     */
    public function boot(): void
    {
        $this->app->make(QuotableThings::class)->add(InvoiceLineType::MembershipTerm, fn (QuoteAsk $ask): ?DueItem => $this->app->make(PlanQuotes::class)->dueItem($ask));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('discountCodeId', fn (): PathRecordResolver => $this->app->make(DiscountCodePathResolver::class));
        $paths->register('discountCodeClaimId', fn (): PathRecordResolver => $this->app->make(DiscountCodeClaimPathResolver::class));
        $paths->register('taxClassKey', fn (): PathRecordResolver => $this->app->make(TaxClassPathResolver::class));
        $paths->register('lineType', fn (): PathRecordResolver => $this->app->make(LineTypePathResolver::class));
        $schemas = $this->app->make(PathParameterSchemas::class);
        $schemas->declare('taxClassKey', 'The tax class\'s key.', pattern: TaxClassPathResolver::KEY_PATTERN, maxLength: TaxClassPathResolver::KEY_MAX_LENGTH);
        $schemas->declare('lineType', 'A type of invoice line.', enum: InvoiceLineType::class);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(DiscountRedemptions::class));
    }
}
