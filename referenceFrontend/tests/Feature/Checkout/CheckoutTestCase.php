<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\ApiClient\CheckoutsPresentation;
use App\Contracts\Pause;
use App\Contracts\RandomSource;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\KeptCheckout;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CountedPause;
use Tests\Support\FixedRandomSource;

/**
 * What the tests of the checkout and of the pages that pay share: the API faked by route, the pause between two reads
 * counted and never waited, a random source that gives the same bytes, and the answers of the checkout operations, each
 * as the contract gives it.
 */
abstract class CheckoutTestCase extends PortalTestCase
{
    /** The secret a checkout of these tests started with. */
    public const string SECRET = 'aCheckoutSecretOfTheTestsThatNoBrowserHolds0123';

    /**
     * The hosts a payment plugin names for its checkout, as the server gives them: host names, as the
     * server's checkout hosts hold them and its contract lists them, with no scheme.
     */
    protected const array PLUGIN_HOSTS = ['script' => ['js.pay.example.com'], 'frame' => ['frames.pay.example.com'], 'connect' => ['api.pay.example.com'], 'image' => [], 'style' => ['css.pay.example.com'], 'font' => ['*.fonts.pay.example.com']];

    /** The hosts the plugin's own checkout script names, as the server gives them. */
    protected const array SCRIPT_HOSTS = ['script' => [], 'frame' => [], 'connect' => ['events.pay.example.com'], 'image' => [], 'style' => [], 'font' => []];

    /** The policy a checkout page of that plugin is given: the strict one, each host over HTTPS under its own directive. */
    protected const string PLUGIN_POLICY = "default-src 'self'; script-src 'self' https://js.pay.example.com; frame-src 'self' https://frames.pay.example.com; "
        ."connect-src 'self' https://api.pay.example.com https://events.pay.example.com; img-src 'self' data:; style-src 'self' https://css.pay.example.com; "
        ."font-src 'self' https://*.fonts.pay.example.com; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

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
     */
    protected function keepCheckout(?array $presentation = null, ?string $returnState = null, ?string $linkRecordId = null): void
    {
        $kept = new KeptCheckout($this->checkoutId, self::SECRET, $presentation === null ? null : CheckoutsPresentation::fromArray($presentation), $returnState, '/portal/payments', 'Back to Billing', $linkRecordId);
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
            'etag' => '"rcb3d8e754d48411b19d2768d70f3330b"',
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
     * @param  list<array{url: string, integrity: ?string}>  $scripts  Its outside scripts.
     * @return array<string, mixed>
     */
    protected static function fields(array $scriptHosts = [], array $scripts = []): array
    {
        return ['type' => 'fields', 'scripts' => $scripts, 'hosts' => self::hosts($scriptHosts), 'settings' => ['checkout' => 'sample-co-1', 'saveMethod' => false], 'url' => null, 'nonceAttribute' => null];
    }

    /**
     * How a checkout at the company's own page is shown.
     *
     * @return array<string, mixed>
     */
    protected static function redirect(): array
    {
        return ['type' => 'redirect', 'scripts' => [], 'hosts' => self::hosts(), 'settings' => [], 'url' => 'https://pay.example.com/checkout/abc', 'nonceAttribute' => null];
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
        return ['etag' => '"r617bb36ea909600bfa06954beada2a95"', 'text' => 'window.mhCheckoutPlugin = { mount: function () {}, submit: function () { return Promise.resolve({}); } };', 'integrity' => 'sha384-sampleIntegrityValueOfTheScript', 'hosts' => $hosts === [] ? self::hosts() : $hosts];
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
        return ['items' => [['id' => $this->pluginId, 'etag' => '"r9a9e6c2f9002b4f02065281e92d972f2"', 'name' => 'Sample payments', 'presents' => $presents, 'savesMethod' => $savesMethod]], 'nextCursor' => null, 'previousCursor' => null];
    }

    /**
     * Two payment plugins on offer, as listPaymentPlugins answers a column that holds both: the
     * development plugin first, then a second, each saving the method entered.
     *
     * @return array<string, mixed>
     */
    protected function twoPlugins(): array
    {
        return ['items' => [
            ['id' => $this->pluginId, 'etag' => '"r9a9e6c2f9002b4f02065281e92d972f2"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => true],
            ['id' => A::id('secondPlugin'), 'etag' => '"r1b7f0a6c2d9e43f58a2c6d0e9f1b3a47"', 'name' => 'Second payments', 'presents' => 'redirect', 'savesMethod' => true],
        ], 'nextCursor' => null, 'previousCursor' => null];
    }

    /**
     * What a start of a checkout answers.
     *
     * @param  bool  $savesMethod  Whether it saves the card entered.
     * @param  int  $amount  What it charges, in cents.
     * @param  ?array<string, mixed>  $presentation  How it is shown; a checkout of fields naming no host where null.
     * @return array<string, mixed>
     */
    protected function started(bool $savesMethod = false, int $amount = 2500, ?array $presentation = null): array
    {
        return ['checkout' => $this->checkout('open', null, $presentation ?? self::fields(), $savesMethod, $amount), 'secret' => self::SECRET];
    }

    /**
     * How a checkout of fields is shown by a plugin that names hosts for every directive ({@see PLUGIN_HOSTS}).
     *
     * @return array<string, mixed>
     */
    protected static function fieldsWithHosts(): array
    {
        return [...self::fields(), 'hosts' => self::PLUGIN_HOSTS, 'scripts' => [['url' => 'https://js.pay.example.com/v1/pay.js', 'integrity' => null]]];
    }

    /**
     * Ask for the checkout page this session was sent to, as a browser does, with the checkout open and its
     * plugin's script naming hosts too, and hold the policy it is given to the plugin's hosts, each over
     * HTTPS under its own directive.
     *
     * @param  array<string, mixed>  $checkout  The checkout as the page reads it, shown with {@see fieldsWithHosts()}.
     */
    protected function assertTheCheckoutPageAllowsItsPluginsHosts(array $checkout): void
    {
        $this->api->respond('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $checkout);
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script(self::SCRIPT_HOSTS));

        $page = $this->get('/checkout/'.$this->checkoutId);

        $page->assertOk()->assertSee('src="https://js.pay.example.com/v1/pay.js"', false);
        $this->assertSame(self::PLUGIN_POLICY, $page->headers->get(ContentSecurityHeaders::HEADER), 'The checkout page allows the hosts its plugin names, and no other.');
    }
}
