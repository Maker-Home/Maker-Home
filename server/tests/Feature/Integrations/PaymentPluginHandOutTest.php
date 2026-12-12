<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\PaymentCaptureRequest;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\PaymentResultUnknown;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PluginState;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PaymentPluginWords;
use App\Services\Integrations\PluginLog;
use App\Services\Integrations\PluginRegistry;
use App\Services\LegacySubscriptions\LegacySubscriptionReportTaker;
use App\Services\PaymentReports\PaymentReportTaker;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\RefusingPaymentReports;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;
use Tests\Support\Integrations\DevelopmentPlugins\SamplePayments\SamplePayments;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Integrations\FakeWebhookReceiver;
use Tests\Support\Integrations\RecordingPaymentReports;
use Tests\Support\MemoryLogger;

/**
 * A payment plugin as the registry hands it out (docs/design.md INT-11, INT-15, PAY-16, section 8.2):
 * only inside its guarded wrapper, which keeps the late answer of every call that acts and drops the
 * late answer of one that does not; answers a fault after the plugin was asked as an outcome not known,
 * apart from every refusal made before asking; hands a plugin that is off to nothing, and one switched
 * on again charges what it keeps; refuses before the plugin is asked what its
 * manifest does not declare, a redirect with no way back and an entry that holds a card number; holds
 * every answer to what was asked, and a plugin's own words to plain text. The application boots with
 * both report takers bound in place of their refusing defaults, no plugin is handed either, and a report a plugin's
 * call brings in through the door twice is taken once, with the plugin's name.
 */
final class PaymentPluginHandOutTest extends IntegrationsTestCase
{
    /** The secret the fake's calls are signed with. */
    private const string SECRET = 'payment-call-secret';

    /** What a fake that sends the payer away changes of its manifest. */
    private const array REDIRECT = ['presents' => 'redirect', 'checkoutScript' => null, 'scriptHosts' => null, 'frameHosts' => null, 'connectHosts' => null, 'redirectHosts' => [FakePaymentGateway::PAGE_HOST]];

    private FakePaymentGateway $provider;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new FakePaymentGateway;
        $this->swap(FakePaymentGateway::class, $this->provider);
    }

    public function test_the_application_boots_with_both_report_takers_bound_and_no_plugin_is_handed_either(): void
    {
        $payments = $this->app->make(PaymentReports::class);
        $subscriptions = $this->app->make(SubscriptionReports::class);
        $plugin = $this->enable($this->placePayments());
        $at = new \DateTimeImmutable('@1800000000');

        // The payment reports part and the legacy subscriptions part each bind a taker in place of the refusing default (P2-29).
        $this->assertInstanceOf(PaymentReportTaker::class, $payments);
        $this->assertInstanceOf(LegacySubscriptionReportTaker::class, $subscriptions);
        DB::transaction(static fn (): true => $payments->record($plugin, new PaymentReport(PaymentReportType::MethodRemoved, 'tok-removed', $at)));
        $this->assertSame(0, DB::table('unmatched_payment_reports')->where('company_reference', 'tok-removed')->count(), 'A report of a method kept nowhere is taken, let go and never kept.');
        $taker = $this->plugin($this->placePayments(['services' => [ClockInterface::class, PaymentReports::class]]));
        $this->assertStringContainsString('a part of this server that a plugin may not have', (string) $taker->unfit, 'A plugin answers its reports, and is never handed the core\'s taker of them.');
        $handed = $this->app->make(PluginRegistry::class)->paymentPlugin($taker);
        $this->assertInstanceOf(Refusal::class, $handed);
    }

    public function test_a_payment_plugin_is_handed_only_inside_its_guard_and_charges_once(): void
    {
        $plugin = $this->enable($this->placePayments());
        $payments = $this->handed($plugin);
        $completion = $this->completion($payments, 'handed', 2500, true);

        $outcome = $payments->completeCheckout($completion);
        $repeat = $payments->completeCheckout($completion);

        $this->assertContains($plugin->name(), array_map(static fn (InstalledPlugin $one): string => $one->name(), $this->app->make(PluginRegistry::class)->ofCapability(Capability::PaymentInterface)));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $repeat);
        $this->assertSame(PaymentOutcome::Succeeded, $outcome->charge?->outcome);
        $this->assertSame([$completion->referenceId => 1], $this->provider->taken);
    }

    public function test_every_call_that_acts_answered_after_the_guards_limit_is_kept_with_its_fault(): void
    {
        $plugin = $this->enable($this->placePayments());
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $charged = $this->chargedBy($payments, $token);
        $hold = $payments->authorize($this->chargeRequest('held', $token));
        $this->assertInstanceOf(PaymentCharge::class, $hold);
        $this->assertNotNull($hold->providerReference);
        $toRelease = $payments->authorize($this->chargeRequest('released', $token));
        $this->assertInstanceOf(PaymentCharge::class, $toRelease);
        $this->assertNotNull($toRelease->providerReference);
        $completion = $this->completion($payments, 'late-complete', 1200);
        $calls = [
            'chargePaymentMethod' => fn (): mixed => $payments->chargePaymentMethod($this->chargeRequest('late-charge', $token)),
            'completeCheckout' => static fn (): mixed => $payments->completeCheckout($completion),
            'refund' => fn (): mixed => $payments->refund($this->refundRequest($charged, 'late-refund', 1800)),
            'deletePaymentMethod' => static fn (): mixed => $payments->deletePaymentMethod($token),
            'authorize' => fn (): mixed => $payments->authorize($this->chargeRequest('late-hold', $token)),
            'capture' => fn (): mixed => $payments->capture(new PaymentCaptureRequest($hold->referenceId, $this->reference('key-late-capture'), (string) $hold->providerReference, $hold->amount, $hold->amount)),
            'void' => static fn (): mixed => $payments->void($toRelease->referenceId, (string) $toRelease->providerReference),
            'cancelSubscription' => fn (): mixed => $payments->cancelSubscription($this->provider->subscriptions[0]),
        ];
        $before = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count();

        $answers = [];
        foreach ($calls as $action => $call) {
            $this->script->misbehave($plugin->name(), $action, 'slow');
            $answers[$action] = $call();
            $this->script->misbehave($plugin->name(), $action, 'answers');
        }

        foreach ($answers as $action => $result) {
            $this->assertNotInstanceOf(Refusal::class, $result, "The company acted on {$action}, so its late answer is kept.");
            $this->assertNotInstanceOf(PaymentResultUnknown::class, $result, "A late answer of {$action} that the contract allows is an answer.");
        }
        $this->assertInstanceOf(PaymentCharge::class, $answers['chargePaymentMethod']);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $answers['completeCheckout']);
        $this->assertInstanceOf(PaymentRefund::class, $answers['refund']);
        $this->assertSame([true, true, true], [$answers['deletePaymentMethod'], $answers['void'], $answers['cancelSubscription']]);
        $types = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('type')->all();
        $this->assertSame(array_fill(0, count($calls), 'timedOut'), array_slice($types, $before), 'Each late call that acts is one fault of its time.');
    }

    public function test_a_checkout_begun_after_the_guards_limit_is_not_used_and_its_time_is_a_fault(): void
    {
        $plugin = $this->enable($this->placePayments());
        $this->script->misbehave($plugin->name(), 'createCheckout', 'slow');

        $start = $this->handed($plugin)->createCheckout($this->checkout($this->reference('late-begin'), 900));

        $this->assertInstanceOf(Refusal::class, $start, 'Beginning moves nothing, so a late beginning is begun again.');
        $this->assertSame(RefusalCode::Unavailable, $start->code);
        $this->assertSame(['timedOut'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_a_fault_after_the_plugin_was_asked_is_an_outcome_unknown_and_never_a_refusal(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $completion = $this->completion($payments, 'thrown-complete', 1200);
        $this->script->misbehave($name, 'completeCheckout', 'throw');
        $this->script->misbehave($name, 'refund', 'nonsenseValue');
        $this->script->misbehave($name, 'getCharge', 'throw');
        $this->script->misbehave($name, 'createCheckout', 'throw');

        $thrown = $payments->completeCheckout($completion);
        $nonsense = $payments->refund(new PaymentRefundRequest($this->reference('nonsense-refund'), $this->reference('key-nonsense-refund'), $completion->referenceId, 'fake-ch-none', new Money(1200, 'USD'), new Money(1200, 'USD')));
        $read = $payments->getCharge($completion->referenceId);
        $begun = $payments->createCheckout($this->checkout($this->reference('thrown-begin'), 900));
        $faults = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count();
        $charged = $payments->chargePaymentMethod($this->chargeRequest('after-faults', $token));

        $this->assertInstanceOf(PaymentResultUnknown::class, $thrown, 'The plugin was asked and threw: money may have moved.');
        $this->assertSame('paymentInterface.completeCheckout', $thrown->action);
        $this->assertInstanceOf(PaymentResultUnknown::class, $nonsense);
        foreach ([$read, $begun] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused, 'A call that moves nothing answers a fault as the core\'s unavailable.');
            $this->assertSame(RefusalCode::Unavailable, $refused->code);
        }
        $this->assertSame(4, $faults);
        $this->assertInstanceOf(PaymentCharge::class, $charged, 'A call that is answered records no fault.');
        $this->assertSame(4, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count());
    }

    public function test_a_plugin_s_own_words_reach_no_record_unless_they_are_plain_and_its_own_refusal_passes_as_itself(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);

        $this->provider->answersWrong['chargePaymentMethod'] = 'refusal';
        $refused = $payments->chargePaymentMethod($this->chargeRequest('worded-refusal', $token));
        $this->provider->answersWrong['chargePaymentMethod'] = 'throwsWords';
        $thrown = $payments->chargePaymentMethod($this->chargeRequest('worded-throw', $token));
        unset($this->provider->answersWrong['chargePaymentMethod']);
        $own = $payments->refund(new PaymentRefundRequest($this->reference('refund-of-none'), $this->reference('key-refund-of-none'), $this->reference('no-such-charge'), 'fake-ch-none', new Money(100, 'USD'), new Money(100, 'USD')));

        $this->assertInstanceOf(Refusal::class, $refused, 'A refusal given in time says nothing was done, whatever its words.');
        $this->assertSame(RefusalCode::InvalidArgument, $refused->code, 'It keeps its code.');
        $this->assertStringNotContainsString('4111', $refused->message.$refused->devMessage, 'Its words are replaced by fixed ones.');
        $this->assertInstanceOf(PaymentResultUnknown::class, $thrown);
        $summaries = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('summary')->all();
        $this->assertCount(2, $summaries);
        foreach ($summaries as $summary) {
            $this->assertStringNotContainsString('4111', (string) $summary, 'A payment company\'s own words never reach the fault record unheld.');
        }
        $this->assertSame(DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('type')->all(), ['nonsense', 'threw']);
        $this->assertInstanceOf(Refusal::class, $own, 'A plugin\'s own plain refusal passes through as itself.');
        $this->assertSame(RefusalCode::NotFound, $own->code);
    }

    public function test_a_refusal_with_no_words_for_a_developer_keeps_its_code_on_a_call_that_acts_and_on_beginning_a_checkout(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $this->provider->answersWrong['chargePaymentMethod'] = 'emptyRefusal';
        $this->provider->answersWrong['createCheckout'] = 'emptyRefusal';

        $charged = $payments->chargePaymentMethod($this->chargeRequest('empty-refusal', $token));
        $begun = $payments->createCheckout($this->checkout($this->reference('empty-begin'), 900));

        $this->assertInstanceOf(Refusal::class, $charged, 'The plugin said nothing was done, in time: that is a refusal, not an outcome not known.');
        $this->assertSame(RefusalCode::Unavailable, $charged->code);
        $this->assertInstanceOf(Refusal::class, $begun);
        $this->assertSame(RefusalCode::InvalidArgument, $begun->code, 'Beginning keeps the plugin\'s own code, never the core\'s unavailable.');
        $this->assertNotSame('', $begun->devMessage);
        $this->assertSame(['nonsense', 'nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('type')->all(), 'Each refusal whose words were held back is a fault.');
        $this->assertSame([], $this->provider->taken, 'Nothing was charged.');
    }

    public function test_a_throw_from_the_guard_itself_after_the_plugin_was_asked_is_an_outcome_unknown(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $this->provider->answersWrong['chargePaymentMethod'] = 'swallowsDatabaseError';
        $this->script->misbehave($name, 'chargePaymentMethod', 'slow');

        $request = $this->chargeRequest('guard-throws', $token);
        DB::beginTransaction();
        try {
            $result = $payments->chargePaymentMethod($request);
        } finally {
            DB::rollBack();
        }

        $this->assertInstanceOf(PaymentResultUnknown::class, $result, 'The late answer\'s fault could not be written, and the company may have acted.');
        $this->assertSame('paymentInterface.chargePaymentMethod', $result->action);
        $this->assertArrayHasKey($request->referenceId, $this->provider->taken);
    }

    public function test_a_reference_or_a_token_not_of_its_shape_is_refused_before_the_plugin_is_asked(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $before = $this->provider->taken;

        $answers = [
            'a counter read' => $payments->getCharge('17'),
            'a card number read' => $payments->getCharge('4111-1111-1111-1111'),
            'a card number charged as a token' => $payments->chargePaymentMethod(new PaymentChargeRequest($this->reference('card-token'), $this->reference('key-card-token'), '4111111111111111', new Money(900, 'USD'), 'Dues')),
            'a card number removed as a token' => $payments->deletePaymentMethod('4111111111111111'),
            'a counter let go' => $payments->void('17', 'fake-hold-1'),
        ];

        foreach ($answers as $what => $result) {
            $this->assertInstanceOf(Refusal::class, $result, $what);
            $this->assertSame(RefusalCode::InvalidArgument, $result->code, $what);
        }
        $this->assertSame($before, $this->provider->taken);
        $this->assertSame(0, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count(), 'A refusal before asking records no fault.');
    }

    public function test_the_read_that_settles_an_outcome_not_known_is_held_to_what_was_asked(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $this->provider->answersWrong['chargePaymentMethod'] = 'amount';
        $request = $this->chargeRequest('settled-wrong', $token);
        $unknown = $payments->chargePaymentMethod($request);
        unset($this->provider->answersWrong['chargePaymentMethod']);
        $this->provider->answersWrong['completeCheckout'] = 'held';
        $completion = $this->completion($payments, 'settled-held', 1200);
        $heldUnknown = $payments->completeCheckout($completion);
        unset($this->provider->answersWrong['completeCheckout']);
        $right = $this->chargeRequest('settled-right', $token);
        $payments->chargePaymentMethod($right);

        $this->assertInstanceOf(PaymentResultUnknown::class, $unknown, 'A charge for another amount answers not known on the call.');
        $this->assertInstanceOf(PaymentResultUnknown::class, $heldUnknown, 'A checkout\'s charge only held answers not known on the call.');
        $this->assertInstanceOf(PaymentCharge::class, $payments->getCharge($request->referenceId), 'A read by the reference alone finds the charge, for reconciliation.');
        $this->assertInstanceOf(PaymentResultUnknown::class, $payments->settleCharge($request), 'The read that settles it holds it to the amount asked, and settles nothing.');
        $this->assertInstanceOf(PaymentResultUnknown::class, $payments->settleCharge($completion), 'The read that settles a checkout holds its charge to being taken.');
        $settled = $payments->settleCharge($right);
        $this->assertInstanceOf(PaymentCharge::class, $settled);
        $this->assertSame($right->referenceId, $settled->referenceId);
        $this->assertNull($payments->settleCharge($this->chargeRequest('never-charged', $token)));
    }

    public function test_a_payment_plugins_own_test_runs_through_its_wrapper_and_its_words_are_held(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $this->provider->answersWrong['selfTest'] = 'throwsWords';

        $outcome = $this->app->make(PluginRegistry::class)->selfTest($plugin);

        $this->assertInstanceOf(Refusal::class, $outcome);
        $this->assertSame(RefusalCode::Unavailable, $outcome->code);
        $faults = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->get(['action', 'summary'])->map(static fn (object $row): array => (array) $row)->all();
        $this->assertSame([['action' => 'paymentInterface.selfTest', 'summary' => PaymentPluginWords::HELD_BACK]], ApiTestCase::withoutTags($faults), 'A payment company\'s own words never reach the fault record unheld, from its own test either.');
    }

    public function test_a_plugin_switched_off_is_handed_to_nothing_and_charges_what_it_keeps_once_it_is_on_again(): void
    {
        $name = $this->placePayments();
        $token = $this->savedToken($this->handed($this->enable($name)));
        $this->enable($name, PluginState::Off);
        $faults = DB::table('plugin_faults')->count();

        $refused = $this->app->make(PluginRegistry::class)->paymentPlugin($this->plugin($name));
        $listed = array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $this->app->make(PluginRegistry::class)->ofCapability(Capability::PaymentInterface));
        $charged = $this->handed($this->enable($name))->chargePaymentMethod($this->chargeRequest('on-again', $token));

        $this->assertInstanceOf(Refusal::class, $refused, 'A plugin that is off is handed nothing.');
        $this->assertNotContains($name, $listed, 'Nor is it listed among the payment plugins handed out.');
        $this->assertSame($faults, DB::table('plugin_faults')->count());
        $this->assertInstanceOf(PaymentCharge::class, $charged, 'Once it is on, the method it keeps is charged again.');
        $this->assertSame(PaymentOutcome::Succeeded, $charged->outcome);
    }

    public function test_an_answer_that_is_not_what_was_asked_is_nonsense_recorded_as_a_fault(): void
    {
        $plugin = $this->enable($this->placePayments());
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $charge = $this->chargedBy($payments, $token);
        $completions = ['amount' => $this->completion($payments, 'other-amount', 900), 'method' => $this->completion($payments, 'unasked-method', 900), 'held' => $this->completion($payments, 'held-not-taken', 900)];
        foreach (['createCheckout', 'chargePaymentMethod', 'getCharge'] as $action) {
            $this->script->misbehave($plugin->name(), $action, 'nonsense');
        }

        $begun = $payments->createCheckout($this->checkout($this->reference('beyond-hosts'), 900));
        $charged = $payments->chargePaymentMethod($this->chargeRequest('asked-for', $token));
        $read = $payments->getCharge($charge->referenceId);
        $this->script->misbehave($plugin->name(), 'chargePaymentMethod', 'answers');
        $wrong = [];
        $this->provider->answersWrong = ['chargePaymentMethod' => 'amount', 'refund' => 'amount'];
        $wrong[] = $payments->chargePaymentMethod($this->chargeRequest('another-amount', $token));
        $wrong[] = $payments->refund($this->refundRequest($charge, 'another-amount', 1800));
        foreach ($completions as $how => $completion) {
            $this->provider->answersWrong = ['completeCheckout' => $how];
            $wrong[] = $payments->completeCheckout($completion);
        }

        foreach ([$begun, $read] as $result) {
            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame(RefusalCode::Unavailable, $result->code);
        }
        $this->assertInstanceOf(PaymentResultUnknown::class, $charged);
        foreach ($wrong as $result) {
            $this->assertInstanceOf(PaymentResultUnknown::class, $result, 'Another amount, a method nobody asked to save, and a checkout\'s charge only held, are not answers.');
        }
        $this->assertSame(array_fill(0, 8, 'nonsense'), DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('type')->all(), 'Hosts its manifest does not name, another charge, and another amount are not answers.');
    }

    public function test_what_its_manifest_does_not_declare_is_refused_before_the_plugin_is_asked(): void
    {
        $payments = $this->handed($this->enable($this->placePayments(['abilities' => []])));
        $outcome = $payments->completeCheckout($this->completion($payments, 'undeclared', 3000, true));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome);
        $this->assertNotNull($outcome->savedMethod);
        $this->assertNotNull($outcome->charge?->providerReference);

        $charged = $payments->chargePaymentMethod($this->chargeRequest('undeclared-charge', $outcome->savedMethod->token));
        $part = $payments->refund($this->refundRequest($outcome->charge, 'undeclared-part', 100));

        foreach ([$charged, $part] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
        }
        $this->assertSame([$outcome->charge->referenceId => 1], $this->provider->taken);
        $this->assertSame([], $this->provider->refunds);
        $this->expectException(\LogicException::class);
        $payments->listSavedMethods(new PaymentPageRequest);
    }

    public function test_a_redirect_with_no_way_back_and_an_entry_that_holds_a_card_number_are_refused_before_the_plugin_is_asked(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->app->forgetInstance(PluginLog::class);
        $this->app->forgetInstance(PluginRegistry::class);
        $this->provider->presents = PaymentPresentationType::Redirect;
        $names = [$this->placePayments(self::REDIRECT), $this->placePayments()];
        $redirect = $this->handed($this->enable($names[0]));
        $fields = $this->handed($this->enable($names[1]));
        $reference = $this->reference('card-entry');

        $noWayBack = $redirect->createCheckout(new PaymentCheckoutRequest($this->reference('no-way-back'), $this->reference('key-no-way-back'), new Money(900, 'USD'), false, 'Dues'));
        $sentAway = $redirect->createCheckout($this->checkout($this->reference('sent-away'), 900));
        $card = $fields->completeCheckout(new PaymentCheckoutCompletion($reference, 'key-'.$reference, new Money(900, 'USD'), false, 'Dues', ['testOutcome' => 'succeeded', 'number' => '4111-1111-1111-1111']));

        $this->assertInstanceOf(Refusal::class, $noWayBack);
        $this->assertSame(RefusalCode::InvalidArgument, $noWayBack->code);
        $this->assertInstanceOf(PaymentCheckout::class, $sentAway);
        $this->assertSame(['https', FakePaymentGateway::PAGE_HOST], [parse_url((string) $sentAway->presentation->url, PHP_URL_SCHEME), parse_url((string) $sentAway->presentation->url, PHP_URL_HOST)]);
        $this->assertInstanceOf(Refusal::class, $card);
        $this->assertSame(RefusalCode::InvalidArgument, $card->code);
        $this->assertCount(1, $this->provider->checkouts);
        $this->assertSame([], $this->provider->taken);
        $warning = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && str_contains((string) $entry['message'], 'card number')));
        $this->assertCount(1, $warning, 'An entry that holds a card number is said at warning, so it can be counted.');
        $this->assertSame($reference, $warning[0]['context']['reference'] ?? null);
        // The plugins' names are the test's own, with random hex digits that can hold any four by chance.
        $this->assertStringNotContainsString('4111', str_replace($names, '', (string) json_encode($log->entries())), 'The entry itself is never written.');
    }

    public function test_a_redirect_to_a_host_its_manifest_does_not_name_and_a_presentation_that_carries_a_secret_are_nonsense(): void
    {
        $this->provider->presents = PaymentPresentationType::Redirect;
        $elsewhere = $this->enable($this->placePayments([...self::REDIRECT, 'redirectHosts' => ['other.example']]));
        $this->provider->presents = PaymentPresentationType::Fields;
        $leaking = $this->placePayments();
        $leaks = $this->enable($leaking, PluginState::InUse, [FakePaymentPlugin::SECRET_SETTING => FakePaymentGateway::FIELDS_HOST]);
        $this->provider->presents = PaymentPresentationType::Redirect;
        $sentElsewhere = $this->handed($elsewhere)->createCheckout($this->checkout($this->reference('sent-elsewhere'), 900));
        $this->provider->presents = PaymentPresentationType::Fields;

        $leaked = $this->handed($leaks)->createCheckout($this->checkout($this->reference('leaked'), 900));

        foreach ([$sentElsewhere, $leaked] as $result) {
            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame(RefusalCode::Unavailable, $result->code);
        }
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $elsewhere->recordId)->pluck('type')->all());
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $leaks->recordId)->pluck('type')->all(), 'A presentation that carries the value of a secret setting is never shown.');
    }

    public function test_each_call_of_an_ability_goes_through_the_wrapper_where_it_is_declared(): void
    {
        $payments = $this->handed($this->enable($this->placePayments()));
        $token = $this->savedToken($payments);
        $request = $this->chargeRequest('held-through', $token);

        $held = $payments->authorize($request);
        $heldAgain = $payments->authorize($request);
        $this->assertInstanceOf(PaymentCharge::class, $held);
        $capture = new PaymentCaptureRequest($request->referenceId, $this->reference('key-capture-through'), (string) $held->providerReference, new Money(1500, 'USD'), $held->amount);
        $taken = $payments->capture($capture);
        $takenAgain = $payments->capture($capture);
        $released = $payments->void($request->referenceId, (string) $held->providerReference);
        $ended = $payments->cancelSubscription($this->provider->subscriptions[0]);

        $this->assertInstanceOf(PaymentCharge::class, $heldAgain);
        $this->assertSame([false, false], [$held->captured, $heldAgain->captured]);
        $this->assertInstanceOf(PaymentCharge::class, $taken);
        $this->assertInstanceOf(PaymentCharge::class, $takenAgain);
        $this->assertSame([true, 1500], [$taken->captured, $taken->amount->amount]);
        $this->assertSame([1, 1], [$this->provider->taken[$request->referenceId], $this->provider->captured[$request->referenceId]]);
        $this->assertInstanceOf(Refusal::class, $released, 'A hold that was taken is never let go.');
        $this->assertSame(RefusalCode::InvalidArgument, $released->code);
        $this->assertTrue($ended);
    }

    public function test_a_plugin_that_declares_an_ability_whose_calls_it_lacks_is_listed_as_not_fitting_and_handed_to_nothing(): void
    {
        $name = $this->placePayments(['class' => SamplePayments::class, 'abilities' => ['chargesPaymentMethods', 'listsSavedMethods'], 'services' => [ClockInterface::class], 'webhook' => null, 'scriptHosts' => [], 'frameHosts' => [], 'connectHosts' => []]);

        $installed = $this->plugin($name);
        $handed = $this->app->make(PluginRegistry::class)->paymentPlugin($installed);

        $this->assertStringContainsString('listsSavedMethods', (string) $installed->unfit, 'What does not fit is decided in one place, and the plugin is listed with the reason.');
        $this->assertInstanceOf(Refusal::class, $installed->fits());
        $this->assertInstanceOf(Refusal::class, $handed);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $handed->code);
    }

    public function test_a_report_brought_in_twice_through_the_door_is_taken_once_with_the_plugin_s_name(): void
    {
        $reports = new RecordingPaymentReports;
        $this->swap(PaymentReports::class, $reports);
        $plugin = $this->enable($this->placePayments());
        $charge = new PaymentCharge('reported-charge-1', 'fake-ch-reported', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'));
        $body = FakePaymentPlugin::chargeCallBody('event-reported', $charge);
        $headers = FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp());

        $this->sendCall($plugin->id, $body, $headers)->assertStatus(204);
        $this->sendCall($plugin->id, $body, $headers)->assertStatus(204);
        $this->workCalls($plugin->id);

        $this->assertCount(1, $reports->reports, 'The second arrival carries the same id of its sender, and is neither stored nor worked again.');
        $this->assertSame([$plugin->name()], $reports->plugins, 'The worker names the plugin whose proven call carried the report.');
        $this->assertSame(['reported-charge-1', 'fake-ch-reported', PaymentOutcome::Succeeded, 1800000000], [$reports->reports[0]->referenceId, $reports->reports[0]->providerReference, $reports->reports[0]->outcome, $reports->reports[0]->at->getTimestamp()]);
    }

    public function test_a_payment_plugins_refusal_of_an_incoming_call_keeps_nothing_of_a_card_on_the_calls_row(): void
    {
        $plugin = $this->enable($this->placePayments());
        $charge = new PaymentCharge('reported-charge-2', 'fake-ch-reported-2', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'));
        $body = FakePaymentPlugin::chargeCallBody('event-refused', $charge);
        $headers = FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp());
        $this->provider->answersWrong['process'] = 'refusal';

        $this->sendCall($plugin->id, $body, $headers)->assertStatus(204);
        $this->workCalls($plugin->id);

        $row = DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->sole();
        $this->assertSame(IncomingWebhookState::Failed->value, $row->state, 'A refusal keeps its code\'s meaning: the call is failed and tried again.');
        $this->assertSame(PaymentPluginWords::REFUSED, $row->last_error, 'The payment company\'s own words are held before the row keeps them.');
        $this->assertStringNotContainsString('4111', (string) json_encode(DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('summary')->all()));
    }

    public function test_only_what_a_payment_plugin_keeps_of_a_call_is_stored_and_none_of_its_card(): void
    {
        $plugin = $this->enable($this->placePayments());
        $charge = new PaymentCharge('kept-charge-of-the-call', 'fake-ch-kept', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'));
        $body = FakePaymentPlugin::chargeCallBody('event-kept', $charge);

        $this->sendCall($plugin->id, $body, FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp()))->assertStatus(204);

        $row = DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->sole();
        $kept = $this->app->make(Keyring::class)->decrypt(IncomingWebhookRows::purpose(), (string) $row->kept_body);
        $this->assertSame(FakePaymentPlugin::keptOf($body), $kept);
        foreach (FakePaymentPlugin::neverKept() as $detail) {
            $this->assertStringContainsString($detail, $body);
            $this->assertStringNotContainsString($detail, $kept, 'No detail of the card the call carried is kept.');
        }
    }

    public function test_what_a_payment_plugin_keeps_that_could_hold_a_card_number_is_nonsense_and_nothing_is_stored(): void
    {
        $plugin = $this->enable($this->placePayments());
        $charge = new PaymentCharge('kept-card-charge-of-the-call', 'fake-ch-kept-card', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'));
        $body = FakePaymentPlugin::chargeCallBody('event-kept-card', $charge);
        $this->provider->answersWrong['keep'] = 'cardNumber';

        $this->sendCall($plugin->id, $body, FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp()))
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame(0, DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->count(), 'A call whose kept body could hold a card\'s number is not stored; its sender sends it again.');
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all(), 'Its answer is the plugin\'s nonsense, recorded as a fault.');
    }

    public function test_a_report_the_core_cannot_take_leaves_its_call_failed_and_holding_its_record(): void
    {
        $this->swap(PaymentReports::class, new RefusingPaymentReports);
        $plugin = $this->enable($this->placePayments());
        $charge = new PaymentCharge('unreported-charge', 'fake-ch-unreported', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'));
        $body = FakePaymentPlugin::chargeCallBody('event-unreported', $charge);
        $headers = FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp());

        $this->sendCall($plugin->id, $body, $headers)->assertStatus(204);
        $this->workCalls($plugin->id);

        $this->assertSame([IncomingWebhookState::Failed->value], DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->pluck('state')->all());
        $this->assertSame([], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all(), 'The core\'s refusal is not the plugin\'s fault.');
    }

    /**
     * Place a folder of the fake payment plugin, with what the test changes.
     *
     * @param  array<string, mixed>  $changes  What differs from the fake's manifest; a null leaves a field out.
     * @return string The plugin's name.
     */
    private function placePayments(array $changes = []): string
    {
        return $this->placePlugin([
            'capability' => Capability::PaymentInterface->value,
            'contractVersion' => PaymentInterface::VERSION,
            'class' => FakePaymentPlugin::class,
            'abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, PaymentAbility::cases()),
            'services' => [ClockInterface::class],
            'presents' => 'fields',
            'checkoutScript' => 'checkout.js',
            'scriptHosts' => [FakePaymentGateway::FIELDS_HOST],
            'frameHosts' => [FakePaymentGateway::FIELDS_HOST],
            'connectHosts' => [FakePaymentGateway::API_HOST],
            ...$changes,
        ]);
    }

    /**
     * Give a plugin a state, with the secret its calls are signed with.
     *
     * @param  string  $name  The plugin's name.
     * @param  PluginState  $state  Its state.
     * @param  array<string, string|int|float|bool|null>  $settings  Its settings.
     */
    #[\Override]
    protected function enable(string $name, PluginState $state = PluginState::InUse, array $settings = []): InstalledPlugin
    {
        return parent::enable($name, $state, $settings === [] && $this->plugin($name)->recordId === null ? [FakePaymentPlugin::SECRET_SETTING => self::SECRET] : $settings);
    }

    /**
     * The plugin as the registry hands it, failing the test where it is refused.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function handed(InstalledPlugin $plugin): GuardedPaymentPlugin
    {
        $handed = $this->app->make(PluginRegistry::class)->paymentPlugin($plugin);
        $this->assertInstanceOf(GuardedPaymentPlugin::class, $handed);

        return $handed;
    }

    /**
     * Save a method through a checkout that charges nothing, and answer its token.
     *
     * @param  GuardedPaymentPlugin  $payments  The plugin.
     */
    private function savedToken(GuardedPaymentPlugin $payments): string
    {
        $saved = $payments->completeCheckout($this->completion($payments, 'save', 0, true));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);

        return $saved->savedMethod->token;
    }

    /**
     * A charge taken from a saved method.
     *
     * @param  GuardedPaymentPlugin  $payments  The plugin.
     * @param  string  $token  The method's token.
     */
    private function chargedBy(GuardedPaymentPlugin $payments, string $token): PaymentCharge
    {
        $charge = $payments->chargePaymentMethod($this->chargeRequest('charged', $token));
        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertNotNull($charge->providerReference);

        return $charge;
    }

    /**
     * A reference of the test's own, of the shape of the system's own ids. Its random part holds no digit,
     * so nothing made from it reads as a card's number, however strictly it is read: a checkout's id at the
     * company carries it into the payer's entry.
     *
     * @param  string  $stem  What it is for.
     */
    private function reference(string $stem): string
    {
        return $stem.'-'.PaymentInterfaceConformance::randomPart(random_bytes(8));
    }

    /**
     * A charge of 18.00 to a saved method, under a reference of its own.
     *
     * @param  string  $stem  What it is for.
     * @param  string  $token  The method's token.
     */
    private function chargeRequest(string $stem, string $token): PaymentChargeRequest
    {
        $reference = $this->reference($stem);

        return new PaymentChargeRequest($reference, 'key-'.$reference, $token, new Money(1800, 'USD'), 'Dues');
    }

    /**
     * A refund of a charge, under a reference of its own.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $stem  What it is for.
     * @param  int  $amount  What it gives back.
     */
    private function refundRequest(PaymentCharge $charge, string $stem, int $amount): PaymentRefundRequest
    {
        $reference = $this->reference($stem);

        return new PaymentRefundRequest($reference, 'key-'.$reference, $charge->referenceId, (string) $charge->providerReference, new Money($amount, 'USD'), $charge->amount);
    }

    /**
     * A checkout to begin, with its way back.
     *
     * @param  string  $reference  Its reference.
     * @param  int  $amount  What it charges.
     * @param  bool  $saveMethod  Whether it saves the method.
     */
    private function checkout(string $reference, int $amount, bool $saveMethod = false): PaymentCheckoutRequest
    {
        return new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), $saveMethod, 'Dues', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.PaymentInterfaceConformance::randomPart(random_bytes(12)));
    }

    /**
     * Begin a checkout through the wrapper and make the completion its entry gives, which succeeds.
     *
     * @param  GuardedPaymentPlugin  $payments  The plugin.
     * @param  string  $stem  What it is for.
     * @param  int  $amount  What it charges.
     * @param  bool  $saveMethod  Whether it saves the method.
     */
    private function completion(GuardedPaymentPlugin $payments, string $stem, int $amount, bool $saveMethod = false): PaymentCheckoutCompletion
    {
        $request = $this->checkout($this->reference($stem), $amount, $saveMethod);
        $start = $payments->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);

        return new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, $request->amount, $saveMethod, 'Dues', ['checkout' => $start->providerReference, 'testOutcome' => 'succeeded'], $start->providerReference);
    }
}
