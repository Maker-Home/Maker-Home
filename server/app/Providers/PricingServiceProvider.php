<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\DiscountCodeInclude;
use App\Http\Controllers\Api\Pricing\ReadDiscountCode;
use App\Http\Resources\Pricing\DiscountCode as DiscountCodeResource;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Models\Pricing\LineTypeTaxClass;
use App\Models\Pricing\Tax;
use App\Models\Pricing\TaxClass;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Pricing\DiscountCodeClaimPathResolver;
use App\Services\Pricing\DiscountCodeClaimsInclude;
use App\Services\Pricing\DiscountCodePathResolver;
use App\Services\Pricing\DiscountCodeResources;
use App\Services\Pricing\DiscountCodeRule;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Pricing\FreeMonthRule;
use App\Services\Pricing\LineTypePathResolver;
use App\Services\Pricing\PlanQuotes;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TableTaxRule;
use App\Services\Pricing\TaxClassPathResolver;
use App\Services\Pricing\TaxClassResource;
use App\Services\Pricing\TaxTable;
use App\Services\Pricing\TaxTableRecordResource;
use App\Services\Pricing\TaxTableResources;
use App\Support\Api\LockedRowResource;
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
 * The pricing part (PAY-17, PAY-65 to PAY-72, INT-10): the tax table, discount codes and their uses, and
 * the price quote.
 *
 * The quote fulfils {@see PriceQuotes}, bound with `singleton()` so it replaces the refusing default
 * whichever service provider runs first. The rules run in the order given here: the free months and the
 * discount code, then the tax table. {@see QuotableThings} is a registry the parts that sell things add
 * to, and {@see ClaimingOrders} is where each part that claims codes registers how its type of order
 * answers whether an order is live.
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
        $this->app->singleton(DiscountCodeClaimsInclude::class);
        $this->app->singleton(DiscountRedemptions::class);
        $this->app->singleton(QuotableThings::class);
        $this->app->singleton(ClaimingOrders::class);
        $this->app->singleton(PricingRules::class, static fn (Application $app): PricingRules => new PricingRules(
            [$app->make(FreeMonthRule::class), $app->make(DiscountCodeRule::class)],
            [$app->make(TableTaxRule::class)],
        ));
        $this->app->singleton(PriceQuotes::class, PricingQuotes::class);
        $this->app->singleton(DiscountCodeResources::class);
        $this->app->singleton(DiscountCodeClaimPathResolver::class);
        $this->app->singleton(DiscountCodePathResolver::class);
        $this->app->singleton(DiscountCodeRule::class);
        $this->app->singleton(FreeMonthRule::class);
        $this->app->singleton(LineTypePathResolver::class);
        $this->app->singleton(PlanQuotes::class);
        $this->app->singleton(PricingQuotes::class);
        $this->app->singleton(TableTaxRule::class);
        $this->app->singleton(TaxClassPathResolver::class);
        $this->app->singleton(TaxTableResources::class);
        $this->app->singleton(TaxClassResource::class);
        $this->app->singleton(TaxTableRecordResource::class);
    }

    /**
     * Join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(DiscountRedemption::class, LineTypeTaxClass::class);
        // A code's claims that stand, an include of its read (API-25).
        $this->app->make(RecordIncludes::class)->add(DiscountCodeInclude::Claims, fn (): RecordInclude => $this->app->make(DiscountCodeClaimsInclude::class));
        $this->app->make(AuditRecordNames::class)->add(DiscountCode::class, Tax::class, TaxClass::class);
        $this->app->make(QuotableThings::class)->add(InvoiceLineType::MembershipTerm, fn (QuoteAsk $ask): ?DueItem => $this->app->make(PlanQuotes::class)->dueItem($ask));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('discountCodeId', fn (): PathRecordResolver => $this->app->make(DiscountCodePathResolver::class));
        $paths->register('discountCodeClaimId', fn (): PathRecordResolver => $this->app->make(DiscountCodeClaimPathResolver::class));
        $paths->register('taxClassKey', fn (): PathRecordResolver => $this->app->make(TaxClassPathResolver::class));
        $paths->register('lineType', fn (): PathRecordResolver => $this->app->make(LineTypePathResolver::class));
        $paths->registerResource('discountCodeId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'discountCodeId', DiscountCode::class, ReadDiscountCode::class, fn (DiscountCode $code): DiscountCodeResource => $this->app->make(DiscountCodeResources::class)->one($code)));
        $paths->registerResource(TaxClassResource::PARAMETER, fn (): PathRecordResource => $this->app->make(TaxClassResource::class));
        $paths->registerResource(TaxTableRecordResource::NAME, fn (): PathRecordResource => $this->app->make(TaxTableRecordResource::class));
        $schemas = $this->app->make(PathParameterSchemas::class);
        $schemas->declare('taxClassKey', 'The tax class\'s key.', pattern: TaxClassPathResolver::KEY_PATTERN, maxLength: TaxClassPathResolver::KEY_MAX_LENGTH);
        $schemas->declare('lineType', 'A type of invoice line.', enum: InvoiceLineType::class);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(DiscountRedemptions::class));
    }
}
