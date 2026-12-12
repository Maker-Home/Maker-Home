<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Controllers\Api\Pricing\ReadDiscountCode;
use App\Http\Resources\Pricing\DiscountCodeWithClaims;
use App\Models\Pricing\DiscountCode;
use App\Services\Pricing\DiscountCodeAnswers;
use App\Services\Pricing\DiscountCodeClaimPathResolver;
use App\Services\Pricing\DiscountCodePathResolver;
use App\Services\Pricing\DiscountCodeRule;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Pricing\FreeMonthRule;
use App\Services\Pricing\LineTypePathResolver;
use App\Services\Pricing\PlanQuotes;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TableTaxRule;
use App\Services\Pricing\TaxClassAnswer;
use App\Services\Pricing\TaxClassPathResolver;
use App\Services\Pricing\TaxTable;
use App\Services\Pricing\TaxTableAnswers;
use App\Services\Pricing\TaxTableRecordAnswer;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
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
 * parameters `discountCodeId`, `discountCodeClaimId`, `taxClassKey` and `lineType`, and answers the records
 * a code and a class name, and the tax table, for the check of a write's `If-Match`; and registers its holder of
 * references to people for a merge.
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
            [$app->make(FreeMonthRule::class), $app->make(DiscountCodeRule::class)],
            [$app->make(TableTaxRule::class)],
        ));
        $this->app->singleton(PriceQuotes::class, PricingQuotes::class);
        $this->app->singleton(DiscountCodeAnswers::class);
        $this->app->singleton(DiscountCodeClaimPathResolver::class);
        $this->app->singleton(DiscountCodePathResolver::class);
        $this->app->singleton(DiscountCodeRule::class);
        $this->app->singleton(FreeMonthRule::class);
        $this->app->singleton(LineTypePathResolver::class);
        $this->app->singleton(PlanQuotes::class);
        $this->app->singleton(PricingQuotes::class);
        $this->app->singleton(TableTaxRule::class);
        $this->app->singleton(TaxClassPathResolver::class);
        $this->app->singleton(TaxTableAnswers::class);
        $this->app->singleton(TaxClassAnswer::class);
        $this->app->singleton(TaxTableRecordAnswer::class);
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
        $paths->registerResource('discountCodeId', fn (): PathRecordResource => new LockedRowAnswer($this->app->make(ReadPermission::class), 'discountCodeId', DiscountCode::class, ReadDiscountCode::class, fn (DiscountCode $code): DiscountCodeWithClaims => $this->app->make(DiscountCodeAnswers::class)->one($code)));
        $paths->registerResource(TaxClassAnswer::PARAMETER, fn (): PathRecordResource => $this->app->make(TaxClassAnswer::class));
        $paths->registerResource(TaxTableRecordAnswer::NAME, fn (): PathRecordResource => $this->app->make(TaxTableRecordAnswer::class));
        $schemas = $this->app->make(PathParameterSchemas::class);
        $schemas->declare('taxClassKey', 'The tax class\'s key.', pattern: TaxClassPathResolver::KEY_PATTERN, maxLength: TaxClassPathResolver::KEY_MAX_LENGTH);
        $schemas->declare('lineType', 'A type of invoice line.', enum: InvoiceLineType::class);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(DiscountRedemptions::class));
    }
}
