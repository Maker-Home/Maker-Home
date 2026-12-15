<?php

declare(strict_types=1);

namespace Tests\Unit\Stubs;

use App\Contracts\Donations\DonationOffers;
use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Contracts\Stubs\StubBinding;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCause;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Memberships\Membership;
use App\Providers\StubsServiceProvider;
use App\Services\Stubs\PlanOnRecordTermPlans;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Stubs\DueItemSources;
use App\Support\Stubs\NoGraceExtensions;
use App\Support\Stubs\PausedCheckoutGuard;
use App\Support\Stubs\RefusingDonationOffers;
use App\Support\Stubs\RefusingPriceQuotes;
use App\Support\Stubs\RefusingRecoveryCaseRepository;
use App\Support\Stubs\RefusingSinglePurposeLinkRepository;
use App\Support\Stubs\RenewalHolds;
use App\Support\Stubs\SinglePurposeLinkTypes;
use Tests\Support\Stubs\FakeCheckoutGuard;
use Tests\Support\Stubs\FakePriceQuotes;
use Tests\TestCase;

/**
 * The contracts later parts fulfil are each bound, so the application is whole without them; a part that binds
 * its own with `singleton()` gets it whichever service provider runs first; and each default, made here
 * and not read from the application, answers as its contract says it does. A default that guards refuses:
 * checkout is paused until the checkout guard is bound.
 *
 * Nothing here asserts which class the application binds, so a part that fulfils a contract edits none of it.
 */
final class StubBindingsTest extends TestCase
{
    /** Each stub's contract. */
    private const array STUBS = [
        CheckoutGuard::class,
        SinglePurposeLinkRepository::class,
        PriceQuotes::class,
        RecoveryCaseRepository::class,
        GraceExtensions::class,
        TermPlans::class,
        DonationOffers::class,
    ];

    public function test_the_application_boots_with_every_seam_bound_once_to_an_implementation_of_its_contract(): void
    {
        foreach (self::STUBS as $contract) {
            $this->assertInstanceOf($contract, $this->app->make($contract), $contract);
            $this->assertSame($this->app->make($contract), $this->app->make($contract), $contract);
        }
        foreach ([DueItemSources::class, RenewalHolds::class, SinglePurposeLinkTypes::class] as $registry) {
            $this->assertSame($this->app->make($registry), $this->app->make($registry), $registry);
        }
    }

    public function test_a_part_that_binds_its_own_gets_it_whether_its_service_provider_runs_before_or_after(): void
    {
        $this->app->singleton(PriceQuotes::class, FakePriceQuotes::class);
        (new StubsServiceProvider($this->app))->register();
        $this->assertInstanceOf(FakePriceQuotes::class, $this->app->make(PriceQuotes::class), 'Bound before the defaults.');

        $this->app->forgetInstance(PriceQuotes::class);
        $this->app->offsetUnset(PriceQuotes::class);
        (new StubsServiceProvider($this->app))->register();
        $this->assertInstanceOf(RefusingPriceQuotes::class, $this->app->make(PriceQuotes::class), 'The default, with nothing bound.');
        $this->app->singleton(PriceQuotes::class, FakePriceQuotes::class);
        $this->assertInstanceOf(FakePriceQuotes::class, $this->app->make(PriceQuotes::class), 'Bound after the defaults.');
    }

    public function test_the_default_checkout_guard_pauses_every_checkout_and_notes_nothing(): void
    {
        $guard = new PausedCheckoutGuard;
        $public = new CheckoutAttempt('203.0.113.9', 'payer@example.org', null, 'sampleSession');
        $signedIn = new CheckoutAttempt('203.0.113.9', payerPersonId: 'samplePayer');

        $this->assertRefused(RefusalCode::CheckoutPaused, $guard->checkStart($public, null));
        $this->assertRefused(RefusalCode::CheckoutPaused, $guard->checkStart($signedIn, null), 'Nothing is open until the guard is bound, a payer of their own invoice included.');
        $guard->recordResult('sampleAttempt', $public, 'sampleFingerprint', true);
        $this->assertRefused(RefusalCode::CheckoutPaused, $guard->checkStart($public, 'sampleAnswer'), 'It notes nothing, and no answer opens it.');
    }

    public function test_the_fake_checkout_guard_starts_open_and_keeps_who_tried_and_how_it_ended(): void
    {
        $guard = new FakeCheckoutGuard;
        $public = new CheckoutAttempt('203.0.113.9', 'payer@example.org', 'sampleLink', 'sampleSession');
        $signedIn = new CheckoutAttempt('203.0.113.9', payerPersonId: 'samplePayer');

        $this->assertTrue($guard->checkStart($public, null));
        $guard->recordResult('sampleAttempt', $public, 'sampleFingerprint', false);
        $guard->askForChallenge('sampleAnswer');
        $this->assertRefused(RefusalCode::ChallengeNeeded, $guard->checkStart($public, null));
        $this->assertTrue($guard->checkStart($public, 'sampleAnswer'));
        $this->assertTrue($guard->checkStart($signedIn, null), 'A signed-in payer paying their own invoice is not challenged.');
        $guard->pause();
        $this->assertRefused(RefusalCode::CheckoutPaused, $guard->checkStart($public, 'sampleAnswer'));
        $this->assertTrue($guard->checkStart($signedIn, null), 'A signed-in payer paying their own invoice is not paused.');

        $this->assertCount(6, $guard->attempts);
        $this->assertSame([['attemptId' => 'sampleAttempt', 'attempt' => $public, 'methodFingerprint' => 'sampleFingerprint', 'paid' => false]], $guard->outcomes);
        $guard->holdOverLimit();
        $this->assertRefused(RefusalCode::OverLimit, $guard->checkStart($signedIn, null), 'Held at its own number, a signed-in payer is refused too.');
    }

    public function test_a_checkout_attempt_is_counted_by_an_address(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CheckoutAttempt(' ');
    }

    public function test_until_their_parts_land_links_prices_cases_and_donations_are_refused_and_no_grace_was_moved(): void
    {
        $this->assertRefused(RefusalCode::Unavailable, (new RefusingSinglePurposeLinkRepository)->issue(SinglePurposeLinkType::PayOverdue, 'sampleCase'));
        $item = new DueItem(InvoiceLineType::Fee, 'sampleFee', 'A sample fee', new Money(500, 'USD'));
        $this->assertRefused(RefusalCode::PriceUnavailable, (new RefusingPriceQuotes)->quote(new PriceRequest([$item], now()->toDateString())));
        $cases = self::recoveryDefault();
        $this->assertRefused(RefusalCode::Unavailable, $cases->open(new OpenRecoveryCaseRequest(InvoiceLineType::Fee, 'sampleFee', 'samplePayer', ['sampleLine'], RecoveryCause::NoSavedMethod)));
        $this->assertNull($cases->findOpenCase(InvoiceLineType::Fee, 'sampleFee'));
        $this->assertRefused(RefusalCode::Unavailable, (new RefusingDonationOffers)->getDueItem('samplePriceOfADonationXy', new Money(500, 'USD'), null));
        $this->assertSame([], (new NoGraceExtensions)->getGraceEndDates([new Membership], now()->toDateTimeImmutable()));
        $this->assertSame([], (new NoGraceExtensions)->getHistoriesByMembership([new Membership]));
    }

    public function test_every_default_carries_the_mark_of_one(): void
    {
        foreach ([PausedCheckoutGuard::class, RefusingSinglePurposeLinkRepository::class, RefusingPriceQuotes::class, RefusingRecoveryCaseRepository::class, NoGraceExtensions::class, PlanOnRecordTermPlans::class, RefusingDonationOffers::class] as $default) {
            $this->assertContains(StubBinding::class, class_implements($default), $default);
        }
        $this->assertNotContains(StubBinding::class, class_implements(FakeCheckoutGuard::class), 'A class a part binds is no default.');
    }

    /**
     * The default of the cases of failed payments, as its contract types it.
     */
    private static function recoveryDefault(): RecoveryCaseRepository
    {
        return new RefusingRecoveryCaseRepository;
    }

    /**
     * Assert that an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  string|true|DueItem|Refusal|array<mixed>  $result  What the stub answered.
     * @param  string  $message  What the assertion is for.
     */
    private function assertRefused(RefusalCode $code, string|true|DueItem|Refusal|array $result, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $result, $message);
        $this->assertSame($code, $result->code, $message);
    }
}
