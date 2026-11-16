<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\ApiClient\CheckoutsPresentation;
use App\Contracts\Pause;
use App\Contracts\RandomSource;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\KeptCheckout;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CountedPause;
use Tests\Support\FixedRandomSource;

/**
 * What the tests of the checkout and of the pages that pay share: the API faked by route, the pause
 * between two reads counted and never waited, a random source that gives the same bytes, and the answers
 * of the checkout operations, each as the contract gives it.
 */
abstract class CheckoutTestCase extends PortalTestCase
{
    /** The secret a checkout of these tests started with. */
    public const string SECRET = 'aCheckoutSecretOfTheTestsThatNoBrowserHolds0123';

    /** The development payment plugin's id. */
    protected string $pluginId;

    /** The checkout's id. */
    protected string $checkoutId;

    /** The pause between two reads. */
    protected CountedPause $pause;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pause = new CountedPause;
        $this->app->instance(Pause::class, $this->pause);
        $this->app->instance(RandomSource::class, new FixedRandomSource);
        $this->pluginId = A::id('plugin');
        $this->checkoutId = A::id('checkout');
    }

    /**
     * Keep a checkout in this browser's session, as a paying page keeps it.
     *
     * @param  ?array<string, mixed>  $presentation  How it is shown, as the API gives it; null for none.
     * @param  ?string  $returnState  The value that names it on the way back.
     * @param  ?string  $linkRecordId  The link's record.
     * @param  ?string  $linkType  The link's type.
     */
    protected function keepCheckout(?array $presentation = null, ?string $returnState = null, ?string $linkRecordId = null, ?string $linkType = null): void
    {
        $kept = new KeptCheckout($this->checkoutId, self::SECRET, $presentation === null ? null : CheckoutsPresentation::fromArray($presentation), $returnState, '/portal/payments', 'Back to Payments', $linkRecordId, $linkType);
        $this->withSession([CheckoutSessions::SESSION => [$this->checkoutId => $kept->toArray()]]);
    }

    /**
     * A checkout, as readCheckout and completeCheckout answer it.
     *
     * @param  string  $state  Its state.
     * @param  ?string  $failureReason  Why it failed.
     * @param  ?array<string, mixed>  $presentation  How it is shown.
     * @param  bool  $savesMethod  Whether it saves the card entered.
     * @param  int  $amount  What it charges, in cents.
     * @return array<string, mixed>
     */
    protected function checkout(string $state, ?string $failureReason = null, ?array $presentation = null, bool $savesMethod = false, int $amount = 2500): array
    {
        return [
            'id' => $this->checkoutId,
            'state' => $state,
            'purpose' => $amount === 0 ? 'savedMethod' : 'invoices',
            'purchaseId' => null,
            'pluginId' => $this->pluginId,
            'amount' => ['amount' => $amount, 'currency' => 'USD'],
            'savesMethod' => $savesMethod,
            'description' => 'Monthly membership',
            'expiresAt' => null,
            'failureReason' => $failureReason,
            'paymentId' => $state === 'succeeded' && $amount > 0 ? A::id('payment') : null,
            'presentation' => $presentation,
        ];
    }

    /**
     * How a checkout of fields is shown, with the hosts given for its script directive.
     *
     * @param  list<string>  $scriptHosts  The hosts its scripts load from.
     * @param  list<array{address: string, integrity: ?string}>  $scripts  Its outside scripts.
     * @return array<string, mixed>
     */
    protected static function fields(array $scriptHosts = [], array $scripts = []): array
    {
        return ['type' => 'fields', 'scripts' => $scripts, 'hosts' => self::hosts($scriptHosts), 'settings' => ['checkout' => 'sample-co-1', 'saveMethod' => false], 'address' => null];
    }

    /**
     * How a checkout at the company's own page is shown.
     *
     * @return array<string, mixed>
     */
    protected static function redirect(): array
    {
        return ['type' => 'redirect', 'scripts' => [], 'hosts' => self::hosts(), 'settings' => [], 'address' => 'https://pay.example.com/checkout/abc'];
    }

    /**
     * The hosts of a page, by directive.
     *
     * @param  list<string>  $script  The script hosts.
     * @param  list<string>  $frame  The frame hosts.
     * @return array<string, list<string>>
     */
    protected static function hosts(array $script = [], array $frame = []): array
    {
        return ['script' => $script, 'frame' => $frame, 'connect' => [], 'image' => [], 'style' => [], 'font' => []];
    }

    /**
     * A plugin's checkout script, as the API gives it.
     *
     * @param  array<string, list<string>>  $hosts  The hosts a page that runs it must allow.
     * @return array<string, mixed>
     */
    protected static function script(array $hosts = []): array
    {
        return ['text' => 'window.mhCheckoutPlugin = { mount: function () {}, submit: function () { return Promise.resolve({}); } };', 'integrity' => 'sha384-sampleIntegrityValueOfTheScript', 'hosts' => $hosts === [] ? self::hosts() : $hosts];
    }

    /**
     * The payment plugins on offer, as listPaymentPlugins answers them.
     *
     * @param  string  $presents  How the first shows its checkout.
     * @param  bool  $savesMethod  Whether it saves the method entered.
     * @return array<string, mixed>
     */
    protected function plugins(string $presents = 'fields', bool $savesMethod = true): array
    {
        return ['items' => [['id' => $this->pluginId, 'name' => 'Sample payments', 'presents' => $presents, 'savesMethod' => $savesMethod]]];
    }

    /**
     * What a start of a checkout answers.
     *
     * @param  bool  $savesMethod  Whether it saves the card entered.
     * @param  int  $amount  What it charges, in cents.
     * @return array<string, mixed>
     */
    protected function started(bool $savesMethod = false, int $amount = 2500): array
    {
        return ['checkout' => $this->checkout('open', null, self::fields(), $savesMethod, $amount), 'secret' => self::SECRET];
    }
}
