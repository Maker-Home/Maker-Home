<?php

declare(strict_types=1);

namespace Tests\Unit\Seams;

use App\Contracts\Donations\DonationOffers;
use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Models\Memberships\Membership;
use App\Providers\SeamsServiceProvider;
use App\Services\Seams\PlanOnRecordTermPlans;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Seams\DueItemSources;
use App\Support\Seams\NoGraceExtensions;
use App\Support\Seams\OpenCheckoutGuard;
use App\Support\Seams\RefusingDonationOffers;
use App\Support\Seams\RefusingPriceQuotes;
use App\Support\Seams\RefusingRecoveryCases;
use App\Support\Seams\RefusingSinglePurposeLinks;
use App\Support\Seams\RenewalHolds;
use App\Support\Seams\SinglePurposeLinkKinds;
use Tests\Support\Seams\FakePriceQuotes;
use Tests\TestCase;

/**
 * The seams later parts fulfil are each bound to a default, so the application is whole without them; a
 * part that binds its own with `singleton()` gets it whichever service provider runs first; and each
 * default answers as its contract says it does until then.
 */
final class SeamDefaultsTest extends TestCase
{
    /** Each seam and the default it is bound to. */
    private const array DEFAULTS = [
        CheckoutGuard::class => OpenCheckoutGuard::class,
        SinglePurposeLinks::class => RefusingSinglePurposeLinks::class,
        PriceQuotes::class => RefusingPriceQuotes::class,
        RecoveryCases::class => RefusingRecoveryCases::class,
        GraceExtensions::class => NoGraceExtensions::class,
        TermPlans::class => PlanOnRecordTermPlans::class,
        DonationOffers::class => RefusingDonationOffers::class,
    ];

    public function test_the_application_boots_with_every_seam_at_its_default_and_each_once(): void
    {
        foreach (self::DEFAULTS as $seam => $default) {
            $this->assertInstanceOf($default, $this->app->make($seam), $seam);
            $this->assertSame($this->app->make($seam), $this->app->make($seam), $seam);
        }
        foreach ([DueItemSources::class, RenewalHolds::class, SinglePurposeLinkKinds::class] as $registry) {
            $this->assertSame($this->app->make($registry), $this->app->make($registry), $registry);
        }
    }

    public function test_a_part_that_binds_its_own_gets_it_whether_its_service_provider_runs_before_or_after(): void
    {
        $this->app->singleton(PriceQuotes::class, FakePriceQuotes::class);
        $this->assertInstanceOf(FakePriceQuotes::class, $this->app->make(PriceQuotes::class), 'After the default.');

        $this->app->forgetInstance(PriceQuotes::class);
        $this->app->offsetUnset(PriceQuotes::class);
        $this->app->singleton(PriceQuotes::class, FakePriceQuotes::class);
        (new SeamsServiceProvider($this->app))->register();
        $this->assertInstanceOf(FakePriceQuotes::class, $this->app->make(PriceQuotes::class), 'Before the default.');
    }

    public function test_until_their_parts_land_checkout_is_open_and_links_prices_cases_and_donations_are_refused(): void
    {
        $guard = $this->app->make(CheckoutGuard::class);
        $this->assertTrue($guard->mayStart('203.0.113.9', null));
        $guard->noteOutcome('203.0.113.9', false);
        $this->assertTrue($guard->mayStart('203.0.113.9', null), 'It notes nothing, so a failure changes nothing.');

        $this->assertRefused(RefusalCode::Unavailable, $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkKind::PayOverdue, 'sampleCase'));
        $item = new DueItem(InvoiceLineKind::Fee, 'sampleFee', 'A sample fee', new Money(500, 'USD'));
        $this->assertRefused(RefusalCode::PriceUnavailable, $this->app->make(PriceQuotes::class)->quote(new PriceRequest([$item], now()->toDateString())));
        $cases = $this->seam(RecoveryCases::class);
        $this->assertRefused(RefusalCode::Unavailable, $cases->open(new RecoveryOpening(InvoiceLineKind::Fee, 'sampleFee', 'samplePayer', ['sampleLine'])));
        $this->assertNull($cases->openCaseOf(InvoiceLineKind::Fee, 'sampleFee'));
        $this->assertRefused(RefusalCode::Unavailable, $this->app->make(DonationOffers::class)->offer(new Money(500, 'USD'), null));
        $this->assertNull($this->seam(GraceExtensions::class)->graceEndsOn(new Membership));
    }

    /**
     * A seam as its contract types it, whatever is bound.
     *
     * @template TSeam of object
     *
     * @param  class-string<TSeam>  $seam  The contract.
     * @return TSeam
     */
    private function seam(string $seam): object
    {
        $bound = $this->app->make($seam);
        $this->assertInstanceOf($seam, $bound);

        return $bound;
    }

    /**
     * Assert that an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  string|DueItem|Refusal|array<mixed>  $answer  What the seam answered.
     */
    private function assertRefused(RefusalCode $code, string|DueItem|Refusal|array $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($code, $answer->code);
    }
}
