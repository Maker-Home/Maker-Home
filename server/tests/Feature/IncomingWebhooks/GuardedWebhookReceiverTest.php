<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentOutcome;
use App\Services\Integrations\GuardedWebhookReceiver;
use App\Services\Integrations\PaymentPluginWords;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginGuard;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\RateLimits\IpAddress;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Integrations\FakePaymentPlugin;

/**
 * The guard around a receiver (docs/design.md INT-11, SEC-26, PAY-1, R313, R317): of a payment plugin, a
 * proof whose reason is not plain words, or whose sender's id reads as a card's number, is nonsense, since
 * both are written to the call's row; and of a call nobody has proven, what its plugin keeps that reads
 * as a card's number, or a keep that throws, is the caller's refused credential and no fault of the
 * plugin's, so the door stores the call refused with no body and counts it against its address, while of
 * a proven call it stays the plugin's fault.
 */
final class GuardedWebhookReceiverTest extends IncomingWebhooksTestCase
{
    /** What could be a card's number, by its checksum and its grouping. */
    private const string CARD = '4111 1111 1111 1111';

    public function test_a_payment_plugins_proof_whose_reason_is_not_plain_words_or_whose_sender_s_id_reads_as_a_card_is_nonsense(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $call = new IncomingWebhook('{}', 'application/json', [], new \DateTimeImmutable);

        foreach ([WebhookVerification::refused('Card '.self::CARD.' was declined.'), WebhookVerification::refused("Two\nlines."), WebhookVerification::verified('r', null, str_replace(' ', '', self::CARD))] as $proof) {
            $this->assertInstanceOf(Refusal::class, $this->guarded($plugin, $proof, true)->verify($call));
            $this->assertInstanceOf(Refusal::class, $this->guarded($plugin, $proof, true)->verifyWithSender($call));
            $this->assertInstanceOf(WebhookVerification::class, $this->guarded($plugin, $proof, false)->verifyWithSender($call), 'Only a payment plugin\'s proof is held to the card check.');
        }
        foreach ([WebhookVerification::refused('The signature is not valid.'), WebhookVerification::verified('r', null, 'evt_20260101_000042')] as $proof) {
            $this->assertInstanceOf(WebhookVerification::class, $this->guarded($plugin, $proof, true)->verify($call));
            $this->assertInstanceOf(WebhookVerification::class, $this->guarded($plugin, $proof, true)->verifyWithSender($call));
        }
        $this->assertSame(array_fill(0, 6, 'nonsense'), DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_what_a_payment_plugin_keeps_of_a_call_nobody_proved_that_reads_as_a_card_or_a_keep_that_throws_is_refused_with_no_fault(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $call = new IncomingWebhook('{"record":"r"}', 'application/json', [], new \DateTimeImmutable);

        $card = $this->guarded($plugin, '{"record":"r","number":"'.self::CARD.'"}', true)->redact($call, false);
        $thrown = $this->guarded($plugin, new \RuntimeException('Card '.self::CARD), true)->redact($call, false);
        $clean = $this->guarded($plugin, '{"record":"r"}', true)->redact($call, false);

        $this->assertInstanceOf(Refusal::class, $card);
        $this->assertInstanceOf(Refusal::class, $thrown);
        $this->assertSame([RefusalCode::NoCredential, RefusalCode::NoCredential], [$card->code, $thrown->code]);
        $this->assertSame('{"record":"r"}', $clean);
        $this->assertSame([], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all(), 'A stranger\'s bytes are no fault of the plugin\'s.');

        $proven = $this->guarded($plugin, '{"record":"r","number":"'.self::CARD.'"}', true)->redact($call);
        $provenThrown = $this->guarded($plugin, new \RuntimeException('It broke.'), true)->redact($call);

        $this->assertInstanceOf(Refusal::class, $proven);
        $this->assertInstanceOf(Refusal::class, $provenThrown);
        $this->assertSame([RefusalCode::Unavailable, RefusalCode::Unavailable], [$proven->code, $provenThrown->code]);
        $this->assertSame(['nonsense', 'threw'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('type')->all(), 'Of a proven call, it is the plugin\'s fault.');
    }

    public function test_a_payment_call_to_be_asked_back_whose_kept_form_reads_as_a_card_is_stored_refused_with_no_body_and_counted_against_its_address(): void
    {
        $provider = new FakePaymentGateway;
        $provider->signsCalls = false;
        $provider->answersWrong['keep'] = 'cardNumber';
        $this->swap(FakePaymentGateway::class, $provider);
        $plugin = $this->enable($this->placePlugin([
            'capability' => Capability::PaymentInterface->value, 'contractVersion' => PaymentInterface::VERSION, 'class' => FakePaymentPlugin::class,
            'abilities' => [...array_map(static fn (PaymentAbility $ability): string => $ability->value, PaymentAbility::cases()), 'verifiesWithSender'],
            'services' => [ClockInterface::class], 'presents' => 'fields', 'checkoutScript' => 'checkout.js',
            'scriptHosts' => [FakePaymentGateway::FIELDS_HOST], 'frameHosts' => [FakePaymentGateway::FIELDS_HOST], 'connectHosts' => [FakePaymentGateway::API_HOST],
        ]), settings: [FakePaymentPlugin::SECRET_SETTING => self::SECRET]);
        $address = '2001:db8:4:'.bin2hex(random_bytes(2)).'::1';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $body = FakePaymentPlugin::chargeCallBody('event-of-a-stranger', new PaymentCharge('charge-a-stranger-names', 'fake-ch-stranger', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000')));

        $this->sendCall($plugin->id, $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $rows = $this->rows($plugin);
        $this->assertCount(1, $rows);
        $this->assertSame(['refused', false, null], [$rows[0]->state, (bool) $rows[0]->proven, $rows[0]->kept_body], 'It is stored refused, with nothing of its body.');
        $this->assertSame('Not proven: what its plugin keeps of it could not be kept.', $rows[0]->last_error);
        $this->assertSame(1, (int) DB::table('security_events')->where('type', 'badCredential')->where('subject', IpAddress::parse($address)?->countedAs())->sum('count'), 'It is counted against the address it came from.');
        $this->assertSame([], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all(), 'It is no fault of the plugin\'s.');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->count(), 'No job is pushed for it.');
    }

    /**
     * A receiver whose every call answers one thing, as the guard hands it out.
     *
     * @param  InstalledPlugin  $plugin  The plugin it is said to be.
     * @param  WebhookVerification|string|\Throwable  $answer  What its proofs answer, what it keeps, or what each call throws.
     * @param  bool  $payments  Whether it is a payment plugin's, whose own words are held.
     */
    private function guarded(InstalledPlugin $plugin, WebhookVerification|string|\Throwable $answer, bool $payments): GuardedWebhookReceiver
    {
        $inner = new readonly class($answer) implements WebhookReceiver
        {
            /**
             * @param  WebhookVerification|string|\Throwable  $answer  What each call answers or throws.
             */
            public function __construct(private WebhookVerification|string|\Throwable $answer) {}

            /**
             * Verify a call as told.
             *
             * @param  IncomingWebhook  $call  The call.
             *
             * @throws \Throwable What it is told to throw.
             */
            #[\Override]
            public function verify(IncomingWebhook $call): WebhookVerification
            {
                return $this->answer instanceof WebhookVerification ? $this->answer : throw $this->thrown();
            }

            /**
             * Redact as it is told.
             *
             * @param  IncomingWebhook  $call  The call as it arrived.
             *
             * @throws \Throwable What it is told to throw.
             */
            #[\Override]
            public function redact(IncomingWebhook $call): string
            {
                return is_string($this->answer) ? $this->answer : throw $this->thrown();
            }

            /**
             * Verify with the sender as told.
             *
             * @param  IncomingWebhook  $call  The call as stored.
             *
             * @throws \Throwable What it is told to throw.
             */
            #[\Override]
            public function verifyWithSender(IncomingWebhook $call): WebhookVerification
            {
                return $this->verify($call);
            }

            /**
             * Handle nothing.
             *
             * @param  IncomingWebhook  $call  The call as stored.
             */
            #[\Override]
            public function handle(IncomingWebhook $call): WebhookResult
            {
                return new WebhookResult('Nothing.');
            }

            /**
             * What it throws when it is told to answer something else.
             */
            private function thrown(): \Throwable
            {
                return $this->answer instanceof \Throwable ? $this->answer : new \LogicException('It was told to answer another call.');
            }
        };

        return new GuardedWebhookReceiver($this->app->make(PluginGuard::class), $plugin, $inner, $payments ? new PaymentPluginWords($this->app->make(PluginFaults::class), $plugin) : null);
    }
}
