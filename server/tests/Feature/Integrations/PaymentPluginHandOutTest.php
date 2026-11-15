<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\PaymentCaptureRequest;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentMethodPage;
use App\Contracts\Capabilities\PaymentOutcomeUnknown;
use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentReportKind;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Enums\Integrations\SubscriptionReportKind;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PaymentPluginWords;
use App\Services\Integrations\PluginLog;
use App\Services\Integrations\PluginRegistry;
use App\Services\PaymentReports\PaymentReportTaker;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PaymentFields;
use App\Support\Integrations\RefusingPaymentReports;
use App\Support\Integrations\RefusingSubscriptionReports;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\Integrations\DevelopmentPlugins\SamplePayments\SamplePayments;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Integrations\FakeWebhookReceiver;
use Tests\Support\Integrations\RecordingPaymentReports;
use Tests\Support\MemoryLogger;

/**
 * A payment plugin as the registry hands it out (docs/design.md INT-11, INT-15, PAY-16, section 8.2):
 * only inside its guarded wrapper, which keeps the late answer of every call that acts and drops the
 * late answer of one that does not; answers a fault after the plugin was asked as an outcome not known,
 * apart from every refusal made before asking; asks a plugin that is history only only to refund and
 * to read, and one that is closing to save nothing new; refuses before the plugin is asked what its
 * manifest does not declare, a redirect with no way back and an entry that holds a card number; holds
 * every answer to what was asked, and a plugin's own words to plain text. The application boots with
 * both report seams at their refusing defaults, no plugin is handed either, and a report a plugin's
 * call brings in through the door twice is taken once, with the plugin's name.
 */
final class PaymentPluginHandOutTest extends IntegrationsTestCase
{
    /** The secret the fake's calls are signed with. */
    private const string SECRET = 'payment-call-secret';

    /** What a fake that sends the payer away changes of its manifest. */
    private const array REDIRECT = ['presents' => 'redirect', 'checkoutScript' => null, 'scriptHosts' => null, 'frameHosts' => null, 'connectHosts' => null, 'redirectHosts' => [FakePaymentCompany::PAGE_HOST]];

    private FakePaymentCompany $company;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->company = new FakePaymentCompany;
        $this->app->instance(FakePaymentCompany::class, $this->company);
    }

    public function test_the_application_boots_with_the_payment_reports_taker_bound_and_the_subscription_seam_at_its_refusing_default(): void
    {
        $payments = $this->app->make(PaymentReports::class);
        $subscriptions = $this->app->make(SubscriptionReports::class);
        $plugin = $this->enable($this->placePayments());
        $at = new \DateTimeImmutable('@1800000000');

        // The payment reports part binds its taker in place of the refusing default (P2-29).
        $this->assertInstanceOf(PaymentReportTaker::class, $payments);
        $this->assertInstanceOf(RefusingSubscriptionReports::class, $subscriptions);
        DB::transaction(static fn (): true => $payments->record($plugin, new PaymentReport(PaymentReportKind::MethodRemoved, 'tok-removed', $at)));
        $this->assertSame(0, DB::table('unmatched_payment_reports')->where('company_reference', 'tok-removed')->count(), 'A report of a method kept nowhere is taken, let go and never kept.');
        $refusedSubscription = $subscriptions->record($plugin, new SubscriptionReport(SubscriptionReportKind::Ended, 'subscription-1', $at));
        $this->assertInstanceOf(Refusal::class, $refusedSubscription);
        $this->assertSame(RefusalCode::Unavailable, $refusedSubscription->code);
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
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $repeat);
        $this->assertSame(PaymentOutcome::Succeeded, $outcome->charge?->outcome);
        $this->assertSame([$completion->reference => 1], $this->company->taken);
    }

    public function test_every_call_that_acts_answered_after_the_guards_limit_is_kept_with_its_fault(): void
    {
        $plugin = $this->enable($this->placePayments());
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $charged = $this->chargedBy($payments, $token);
        $hold = $payments->authorize($this->chargeRequest('held', $token));
        $this->assertInstanceOf(PaymentCharge::class, $hold);
        $this->assertNotNull($hold->companyReference);
        $toRelease = $payments->authorize($this->chargeRequest('released', $token));
        $this->assertInstanceOf(PaymentCharge::class, $toRelease);
        $this->assertNotNull($toRelease->companyReference);
        $completion = $this->completion($payments, 'late-complete', 1200);
        $calls = [
            'chargeSavedMethod' => fn (): mixed => $payments->chargeSavedMethod($this->chargeRequest('late-charge', $token)),
            'completeCheckout' => static fn (): mixed => $payments->completeCheckout($completion),
            'refund' => fn (): mixed => $payments->refund($this->refundRequest($charged, 'late-refund', 1800)),
            'removeMethod' => static fn (): mixed => $payments->removeMethod($token),
            'authorize' => fn (): mixed => $payments->authorize($this->chargeRequest('late-hold', $token)),
            'capture' => fn (): mixed => $payments->capture(new PaymentCaptureRequest($hold->reference, $this->reference('key-late-capture'), (string) $hold->companyReference, $hold->amount, $hold->amount)),
            'release' => static fn (): mixed => $payments->release($toRelease->reference, (string) $toRelease->companyReference),
            'endSubscription' => fn (): mixed => $payments->endSubscription($this->company->subscriptions[0]),
        ];
        $before = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count();

        $answers = [];
        foreach ($calls as $action => $call) {
            $this->script->misbehave($plugin->name(), $action, 'slow');
            $answers[$action] = $call();
            $this->script->misbehave($plugin->name(), $action, 'answers');
        }

        foreach ($answers as $action => $answer) {
            $this->assertNotInstanceOf(Refusal::class, $answer, "The company acted on {$action}, so its late answer is kept.");
            $this->assertNotInstanceOf(PaymentOutcomeUnknown::class, $answer, "A late answer of {$action} that the contract allows is an answer.");
        }
        $this->assertInstanceOf(PaymentCharge::class, $answers['chargeSavedMethod']);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $answers['completeCheckout']);
        $this->assertInstanceOf(PaymentRefund::class, $answers['refund']);
        $this->assertSame([true, true, true], [$answers['removeMethod'], $answers['release'], $answers['endSubscription']]);
        $kinds = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('kind')->all();
        $this->assertSame(array_fill(0, count($calls), 'timedOut'), array_slice($kinds, $before), 'Each late call that acts is one fault of its time.');
    }

    public function test_a_checkout_begun_after_the_guards_limit_is_not_used_and_its_time_is_a_fault(): void
    {
        $plugin = $this->enable($this->placePayments());
        $this->script->misbehave($plugin->name(), 'beginCheckout', 'slow');

        $start = $this->handed($plugin)->beginCheckout($this->checkout($this->reference('late-begin'), 900));

        $this->assertInstanceOf(Refusal::class, $start, 'Beginning moves nothing, so a late beginning is begun again.');
        $this->assertSame(RefusalCode::Unavailable, $start->code);
        $this->assertSame(['timedOut'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('kind')->all());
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
        $this->script->misbehave($name, 'readCharge', 'throw');
        $this->script->misbehave($name, 'beginCheckout', 'throw');

        $thrown = $payments->completeCheckout($completion);
        $nonsense = $payments->refund(new PaymentRefundRequest($this->reference('nonsense-refund'), $this->reference('key-nonsense-refund'), $completion->reference, 'fake-ch-none', new Money(1200, 'USD'), new Money(1200, 'USD')));
        $read = $payments->readCharge($completion->reference);
        $begun = $payments->beginCheckout($this->checkout($this->reference('thrown-begin'), 900));
        $faults = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count();
        $past = $this->handed($this->enable($name, PluginState::HistoryOnly), PluginWork::Past);
        $refusedFirst = $past->chargeSavedMethod($this->chargeRequest('before-asking', $token));

        $this->assertInstanceOf(PaymentOutcomeUnknown::class, $thrown, 'The plugin was asked and threw: money may have moved.');
        $this->assertSame('paymentInterface.completeCheckout', $thrown->action);
        $this->assertInstanceOf(PaymentOutcomeUnknown::class, $nonsense);
        foreach ([$read, $begun] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused, 'A call that moves nothing answers a fault as the core\'s unavailable.');
            $this->assertSame(RefusalCode::Unavailable, $refused->code);
        }
        $this->assertInstanceOf(Refusal::class, $refusedFirst, 'A call refused before the plugin is asked is a refusal.');
        $this->assertSame(RefusalCode::Unavailable, $refusedFirst->code);
        $this->assertSame(4, $faults);
        $this->assertSame(4, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count(), 'A refusal before asking records no fault.');
    }

    public function test_a_plugin_s_own_words_reach_no_record_unless_they_are_plain_and_its_own_refusal_passes_as_itself(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);

        $this->company->answersWrong['chargeSavedMethod'] = 'refusal';
        $refused = $payments->chargeSavedMethod($this->chargeRequest('worded-refusal', $token));
        $this->company->answersWrong['chargeSavedMethod'] = 'throwsWords';
        $thrown = $payments->chargeSavedMethod($this->chargeRequest('worded-throw', $token));
        unset($this->company->answersWrong['chargeSavedMethod']);
        $own = $payments->refund(new PaymentRefundRequest($this->reference('refund-of-none'), $this->reference('key-refund-of-none'), $this->reference('no-such-charge'), 'fake-ch-none', new Money(100, 'USD'), new Money(100, 'USD')));

        $this->assertInstanceOf(Refusal::class, $refused, 'A refusal given in time says nothing was done, whatever its words.');
        $this->assertSame(RefusalCode::Malformed, $refused->code, 'It keeps its code.');
        $this->assertStringNotContainsString('4111', $refused->message.$refused->devMessage, 'Its words are replaced by fixed ones.');
        $this->assertInstanceOf(PaymentOutcomeUnknown::class, $thrown);
        $summaries = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('summary')->all();
        $this->assertCount(2, $summaries);
        foreach ($summaries as $summary) {
            $this->assertStringNotContainsString('4111', (string) $summary, 'A payment company\'s own words never reach the fault record unheld.');
        }
        $this->assertSame(DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('kind')->all(), ['nonsense', 'threw']);
        $this->assertInstanceOf(Refusal::class, $own, 'A plugin\'s own plain refusal passes through as itself.');
        $this->assertSame(RefusalCode::NotFound, $own->code);
    }

    public function test_a_refusal_with_no_words_for_a_developer_keeps_its_code_on_a_call_that_acts_and_on_beginning_a_checkout(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $this->company->answersWrong['chargeSavedMethod'] = 'emptyRefusal';
        $this->company->answersWrong['beginCheckout'] = 'emptyRefusal';

        $charged = $payments->chargeSavedMethod($this->chargeRequest('empty-refusal', $token));
        $begun = $payments->beginCheckout($this->checkout($this->reference('empty-begin'), 900));

        $this->assertInstanceOf(Refusal::class, $charged, 'The plugin said nothing was done, in time: that is a refusal, not an outcome not known.');
        $this->assertSame(RefusalCode::Unavailable, $charged->code);
        $this->assertInstanceOf(Refusal::class, $begun);
        $this->assertSame(RefusalCode::Malformed, $begun->code, 'Beginning keeps the plugin\'s own code, never the core\'s unavailable.');
        $this->assertNotSame('', $begun->devMessage);
        $this->assertSame(['nonsense', 'nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('kind')->all(), 'Each refusal whose words were held back is a fault.');
        $this->assertSame([], $this->company->taken, 'Nothing was charged.');
    }

    public function test_a_throw_from_the_guard_itself_after_the_plugin_was_asked_is_an_outcome_unknown(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $this->company->answersWrong['chargeSavedMethod'] = 'swallowsDatabaseError';
        $this->script->misbehave($name, 'chargeSavedMethod', 'slow');

        $request = $this->chargeRequest('guard-throws', $token);
        DB::beginTransaction();
        try {
            $answer = $payments->chargeSavedMethod($request);
        } finally {
            DB::rollBack();
        }

        $this->assertInstanceOf(PaymentOutcomeUnknown::class, $answer, 'The late answer\'s fault could not be written, and the company may have acted.');
        $this->assertSame('paymentInterface.chargeSavedMethod', $answer->action);
        $this->assertArrayHasKey($request->reference, $this->company->taken);
    }

    public function test_a_reference_or_a_token_not_of_its_shape_is_refused_before_the_plugin_is_asked(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $before = $this->company->taken;

        $answers = [
            'a counter read' => $payments->readCharge('17'),
            'a card number read' => $payments->readCharge('4111-1111-1111-1111'),
            'a card number charged as a token' => $payments->chargeSavedMethod(new PaymentChargeRequest($this->reference('card-token'), $this->reference('key-card-token'), '4111111111111111', new Money(900, 'USD'), 'Dues')),
            'a card number removed as a token' => $payments->removeMethod('4111111111111111'),
            'a counter let go' => $payments->release('17', 'fake-hold-1'),
        ];

        foreach ($answers as $what => $answer) {
            $this->assertInstanceOf(Refusal::class, $answer, $what);
            $this->assertSame(RefusalCode::Malformed, $answer->code, $what);
        }
        $this->assertSame($before, $this->company->taken);
        $this->assertSame(0, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count(), 'A refusal before asking records no fault.');
    }

    public function test_the_read_that_settles_an_outcome_not_known_is_held_to_what_was_asked(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $this->company->answersWrong['chargeSavedMethod'] = 'amount';
        $request = $this->chargeRequest('settled-wrong', $token);
        $unknown = $payments->chargeSavedMethod($request);
        unset($this->company->answersWrong['chargeSavedMethod']);
        $this->company->answersWrong['completeCheckout'] = 'held';
        $completion = $this->completion($payments, 'settled-held', 1200);
        $heldUnknown = $payments->completeCheckout($completion);
        unset($this->company->answersWrong['completeCheckout']);
        $right = $this->chargeRequest('settled-right', $token);
        $payments->chargeSavedMethod($right);

        $this->assertInstanceOf(PaymentOutcomeUnknown::class, $unknown, 'A charge for another amount answers not known on the call.');
        $this->assertInstanceOf(PaymentOutcomeUnknown::class, $heldUnknown, 'A checkout\'s charge only held answers not known on the call.');
        $this->assertInstanceOf(PaymentCharge::class, $payments->readCharge($request->reference), 'A read by the reference alone finds the charge, for reconciliation.');
        $this->assertInstanceOf(PaymentOutcomeUnknown::class, $payments->settleCharge($request), 'The read that settles it holds it to the amount asked, and settles nothing.');
        $this->assertInstanceOf(PaymentOutcomeUnknown::class, $payments->settleCharge($completion), 'The read that settles a checkout holds its charge to being taken.');
        $settled = $payments->settleCharge($right);
        $this->assertInstanceOf(PaymentCharge::class, $settled);
        $this->assertSame($right->reference, $settled->reference);
        $this->assertNull($payments->settleCharge($this->chargeRequest('never-charged', $token)));
    }

    public function test_a_payment_plugins_own_test_runs_through_its_wrapper_and_its_words_are_held(): void
    {
        $name = $this->placePayments();
        $plugin = $this->enable($name);
        $this->company->answersWrong['selfTest'] = 'throwsWords';

        $outcome = $this->app->make(PluginRegistry::class)->selfTest($plugin);

        $this->assertInstanceOf(Refusal::class, $outcome);
        $this->assertSame(RefusalCode::Unavailable, $outcome->code);
        $faults = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->get(['action', 'summary'])->map(static fn (object $row): array => (array) $row)->all();
        $this->assertSame([['action' => 'paymentInterface.selfTest', 'summary' => PaymentPluginWords::HELD_BACK]], $faults, 'A payment company\'s own words never reach the fault record unheld, from its own test either.');
    }

    public function test_a_history_only_plugin_refunds_and_reads_and_is_refused_every_other_call_that_acts(): void
    {
        $name = $this->placePayments();
        $payments = $this->handed($this->enable($name));
        $token = $this->savedToken($payments);
        $charge = $this->chargedBy($payments, $token);
        $hold = $payments->authorize($this->chargeRequest('held-before-history', $token));
        $this->assertInstanceOf(PaymentCharge::class, $hold);
        $past = $this->handed($this->enable($name, PluginState::HistoryOnly), PluginWork::Past);
        $period = new PaymentPeriodRequest(new \DateTimeImmutable('@1700000000'), new \DateTimeImmutable('@1900000000'));
        $faults = DB::table('plugin_faults')->count();

        $refund = $past->refund($this->refundRequest($charge, 'refund-history', 1800));
        $reads = [$past->readCharge($charge->reference), $past->listSavedMethods(new PaymentPageRequest), $past->readSettlements($period), $past->readOutsidePayments($period), $past->readHandedOverMethod('tok-handed-over')];
        $refused = [
            $past->chargeSavedMethod($this->chargeRequest('after-history', $token)),
            $past->beginCheckout($this->checkout($this->reference('begun-history'), 100)),
            $past->completeCheckout(new PaymentCheckoutCompletion($this->reference('completed-history'), $this->reference('key-completed-history'), new Money(100, 'USD'), false, 'Dues', ['testOutcome' => 'succeeded'])),
            $past->removeMethod($token),
            $past->authorize($this->chargeRequest('held-history', $token)),
            $past->capture(new PaymentCaptureRequest($hold->reference, $this->reference('key-capture-history'), (string) $hold->companyReference, $hold->amount, $hold->amount)),
            $past->release($hold->reference, (string) $hold->companyReference),
            $past->endSubscription($this->company->subscriptions[0]),
        ];

        $this->assertInstanceOf(Refusal::class, $this->app->make(PluginRegistry::class)->paymentPlugin($this->plugin($name), PluginWork::Ongoing));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertSame(PaymentOutcome::Succeeded, $refund->outcome);
        $this->assertInstanceOf(PaymentCharge::class, $reads[0]);
        $this->assertInstanceOf(PaymentMethodPage::class, $reads[1]);
        $this->assertInstanceOf(PaymentSettlementPage::class, $reads[2]);
        $this->assertInstanceOf(PaymentOutsidePage::class, $reads[3]);
        $this->assertNull($reads[4]);
        foreach ($refused as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }
        $this->assertSame($faults, DB::table('plugin_faults')->count(), 'Each was refused before the plugin was asked.');
        $this->assertArrayNotHasKey('after-history', $this->company->taken);
        $this->assertSame([], array_filter(array_keys($this->company->checkouts), static fn (string $reference): bool => str_starts_with($reference, 'begun-history')));
        $this->assertArrayHasKey($token, $this->company->methods);
        $this->assertSame([false, false], [$this->company->charges[$hold->reference]->captured, $this->company->charges[$hold->reference]->released]);
        $this->assertSame([], $this->company->endedSubscriptions);
    }

    public function test_a_closing_plugin_saves_no_new_method_and_goes_on_charging_what_it_has(): void
    {
        $name = $this->placePayments();
        $token = $this->savedToken($this->handed($this->enable($name)));
        $this->enable($name, PluginState::Closing);
        $ongoing = $this->handed($this->plugin($name), PluginWork::Ongoing);
        $saving = new PaymentCheckoutCompletion($this->reference('closing-save'), $this->reference('key-closing-save'), new Money(1000, 'USD'), true, 'Dues', ['testOutcome' => 'succeeded']);

        $new = $this->app->make(PluginRegistry::class)->paymentPlugin($this->plugin($name));
        $saved = $ongoing->completeCheckout($saving);
        $charged = $ongoing->chargeSavedMethod($this->chargeRequest('closing-charge', $token));

        $this->assertInstanceOf(Refusal::class, $new);
        $this->assertInstanceOf(Refusal::class, $saved);
        $this->assertSame(RefusalCode::Unavailable, $saved->code);
        $this->assertInstanceOf(PaymentCharge::class, $charged);
        $this->assertArrayNotHasKey($saving->reference, $this->company->taken);
    }

    public function test_an_answer_that_is_not_what_was_asked_is_nonsense_recorded_as_a_fault(): void
    {
        $plugin = $this->enable($this->placePayments());
        $payments = $this->handed($plugin);
        $token = $this->savedToken($payments);
        $charge = $this->chargedBy($payments, $token);
        $completions = ['amount' => $this->completion($payments, 'other-amount', 900), 'method' => $this->completion($payments, 'unasked-method', 900), 'held' => $this->completion($payments, 'held-not-taken', 900)];
        foreach (['beginCheckout', 'chargeSavedMethod', 'readCharge'] as $action) {
            $this->script->misbehave($plugin->name(), $action, 'nonsense');
        }

        $begun = $payments->beginCheckout($this->checkout($this->reference('beyond-hosts'), 900));
        $charged = $payments->chargeSavedMethod($this->chargeRequest('asked-for', $token));
        $read = $payments->readCharge($charge->reference);
        $this->script->misbehave($plugin->name(), 'chargeSavedMethod', 'answers');
        $wrong = [];
        $this->company->answersWrong = ['chargeSavedMethod' => 'amount', 'refund' => 'amount'];
        $wrong[] = $payments->chargeSavedMethod($this->chargeRequest('another-amount', $token));
        $wrong[] = $payments->refund($this->refundRequest($charge, 'another-amount', 1800));
        foreach ($completions as $how => $completion) {
            $this->company->answersWrong = ['completeCheckout' => $how];
            $wrong[] = $payments->completeCheckout($completion);
        }

        foreach ([$begun, $read] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }
        $this->assertInstanceOf(PaymentOutcomeUnknown::class, $charged);
        foreach ($wrong as $answer) {
            $this->assertInstanceOf(PaymentOutcomeUnknown::class, $answer, 'Another amount, a method nobody asked to save, and a checkout\'s charge only held, are not answers.');
        }
        $this->assertSame(array_fill(0, 8, 'nonsense'), DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->orderBy('id')->pluck('kind')->all(), 'Hosts its manifest does not name, another charge, and another amount are not answers.');
    }

    public function test_what_its_manifest_does_not_declare_is_refused_before_the_plugin_is_asked(): void
    {
        $payments = $this->handed($this->enable($this->placePayments(['abilities' => []])));
        $outcome = $payments->completeCheckout($this->completion($payments, 'undeclared', 3000, true));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
        $this->assertNotNull($outcome->savedMethod);
        $this->assertNotNull($outcome->charge?->companyReference);

        $charged = $payments->chargeSavedMethod($this->chargeRequest('undeclared-charge', $outcome->savedMethod->token));
        $part = $payments->refund($this->refundRequest($outcome->charge, 'undeclared-part', 100));

        foreach ([$charged, $part] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::Malformed, $refused->code);
        }
        $this->assertSame([$outcome->charge->reference => 1], $this->company->taken);
        $this->assertSame([], $this->company->refunds);
        $this->expectException(\LogicException::class);
        $payments->listSavedMethods(new PaymentPageRequest);
    }

    public function test_a_redirect_with_no_way_back_and_an_entry_that_holds_a_card_number_are_refused_before_the_plugin_is_asked(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(PluginLog::class);
        $this->app->forgetInstance(PluginRegistry::class);
        $this->company->presents = PaymentPresentationKind::Redirect;
        $redirect = $this->handed($this->enable($this->placePayments(self::REDIRECT)));
        $fields = $this->handed($this->enable($this->placePayments()));
        $reference = $this->reference('card-entry');

        $noWayBack = $redirect->beginCheckout(new PaymentCheckoutRequest($this->reference('no-way-back'), $this->reference('key-no-way-back'), new Money(900, 'USD'), false, 'Dues'));
        $sentAway = $redirect->beginCheckout($this->checkout($this->reference('sent-away'), 900));
        $card = $fields->completeCheckout(new PaymentCheckoutCompletion($reference, 'key-'.$reference, new Money(900, 'USD'), false, 'Dues', ['testOutcome' => 'succeeded', 'number' => '4111-1111-1111-1111']));

        $this->assertInstanceOf(Refusal::class, $noWayBack);
        $this->assertSame(RefusalCode::Malformed, $noWayBack->code);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $sentAway);
        $this->assertSame(['https', FakePaymentCompany::PAGE_HOST], [parse_url((string) $sentAway->presentation->address, PHP_URL_SCHEME), parse_url((string) $sentAway->presentation->address, PHP_URL_HOST)]);
        $this->assertInstanceOf(Refusal::class, $card);
        $this->assertSame(RefusalCode::Malformed, $card->code);
        $this->assertCount(1, $this->company->checkouts);
        $this->assertSame([], $this->company->taken);
        $warning = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && str_contains((string) $entry['message'], 'card number')));
        $this->assertCount(1, $warning, 'An entry that holds a card number is said at warning, so it can be counted.');
        $this->assertSame($reference, $warning[0]['context']['reference'] ?? null);
        $this->assertStringNotContainsString('4111', (string) json_encode($log->entries()), 'The entry itself is never written.');
    }

    public function test_a_redirect_to_a_host_its_manifest_does_not_name_and_a_presentation_that_carries_a_secret_are_nonsense(): void
    {
        $this->company->presents = PaymentPresentationKind::Redirect;
        $elsewhere = $this->enable($this->placePayments([...self::REDIRECT, 'redirectHosts' => ['other.example']]));
        $this->company->presents = PaymentPresentationKind::Fields;
        $leaking = $this->placePayments();
        $leaks = $this->enable($leaking, PluginState::InUse, [FakePaymentPlugin::SECRET_SETTING => FakePaymentCompany::FIELDS_HOST]);
        $this->company->presents = PaymentPresentationKind::Redirect;
        $sentElsewhere = $this->handed($elsewhere)->beginCheckout($this->checkout($this->reference('sent-elsewhere'), 900));
        $this->company->presents = PaymentPresentationKind::Fields;

        $leaked = $this->handed($leaks)->beginCheckout($this->checkout($this->reference('leaked'), 900));

        foreach ([$sentElsewhere, $leaked] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $elsewhere->recordId)->pluck('kind')->all());
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $leaks->recordId)->pluck('kind')->all(), 'A presentation that carries the value of a secret setting is never shown.');
    }

    public function test_each_call_of_an_ability_goes_through_the_wrapper_where_it_is_declared(): void
    {
        $payments = $this->handed($this->enable($this->placePayments()));
        $token = $this->savedToken($payments);
        $request = $this->chargeRequest('held-through', $token);

        $held = $payments->authorize($request);
        $heldAgain = $payments->authorize($request);
        $this->assertInstanceOf(PaymentCharge::class, $held);
        $capture = new PaymentCaptureRequest($request->reference, $this->reference('key-capture-through'), (string) $held->companyReference, new Money(1500, 'USD'), $held->amount);
        $taken = $payments->capture($capture);
        $takenAgain = $payments->capture($capture);
        $released = $payments->release($request->reference, (string) $held->companyReference);
        $ended = $payments->endSubscription($this->company->subscriptions[0]);

        $this->assertInstanceOf(PaymentCharge::class, $heldAgain);
        $this->assertSame([false, false], [$held->captured, $heldAgain->captured]);
        $this->assertInstanceOf(PaymentCharge::class, $taken);
        $this->assertInstanceOf(PaymentCharge::class, $takenAgain);
        $this->assertSame([true, 1500], [$taken->captured, $taken->amount->amount]);
        $this->assertSame([1, 1], [$this->company->taken[$request->reference], $this->company->captured[$request->reference]]);
        $this->assertInstanceOf(Refusal::class, $released, 'A hold that was taken is never let go.');
        $this->assertSame(RefusalCode::Malformed, $released->code);
        $this->assertTrue($ended);
    }

    public function test_a_plugin_that_declares_an_ability_whose_calls_it_lacks_is_listed_as_not_fitting_and_handed_to_nothing(): void
    {
        $name = $this->placePayments(['class' => SamplePayments::class, 'abilities' => ['chargesSavedMethod', 'adoptsSavedMethods'], 'services' => [ClockInterface::class], 'webhook' => null, 'scriptHosts' => [], 'frameHosts' => [], 'connectHosts' => []]);

        $installed = $this->plugin($name);
        $handed = $this->app->make(PluginRegistry::class)->paymentPlugin($installed);

        $this->assertStringContainsString('adoptsSavedMethods', (string) $installed->unfit, 'What does not fit is decided in one place, and the plugin is listed with the reason.');
        $this->assertInstanceOf(Refusal::class, $installed->fits());
        $this->assertInstanceOf(Refusal::class, $handed);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $handed->code);
    }

    public function test_a_report_brought_in_twice_through_the_door_is_taken_once_with_the_plugin_s_name(): void
    {
        $reports = new RecordingPaymentReports;
        $this->app->instance(PaymentReports::class, $reports);
        $plugin = $this->enable($this->placePayments());
        $charge = new PaymentCharge('reported-charge-1', 'fake-ch-reported', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'));
        $body = FakePaymentPlugin::chargeCallBody('event-reported', $charge);
        $headers = FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp());

        $this->sendCall($plugin->id, $body, $headers)->assertStatus(204);
        $this->sendCall($plugin->id, $body, $headers)->assertStatus(204);
        $this->workCalls($plugin->id);

        $this->assertCount(1, $reports->reports, 'The second arrival carries the same id of its sender, and is neither stored nor worked again.');
        $this->assertSame([$plugin->name()], $reports->plugins, 'The worker names the plugin whose proven call carried the report.');
        $this->assertSame(['reported-charge-1', 'fake-ch-reported', PaymentOutcome::Succeeded, 1800000000], [$reports->reports[0]->reference, $reports->reports[0]->companyReference, $reports->reports[0]->outcome, $reports->reports[0]->at->getTimestamp()]);
    }

    public function test_a_payment_plugins_refusal_of_an_incoming_call_keeps_nothing_of_a_card_on_the_calls_row(): void
    {
        $plugin = $this->enable($this->placePayments());
        $charge = new PaymentCharge('reported-charge-2', 'fake-ch-reported-2', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'));
        $body = FakePaymentPlugin::chargeCallBody('event-refused', $charge);
        $headers = FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp());
        $this->company->answersWrong['process'] = 'refusal';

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
        $this->company->answersWrong['keep'] = 'cardNumber';

        $this->sendCall($plugin->id, $body, FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp()))
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame(0, DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->count(), 'A call whose kept body could hold a card\'s number is not stored; its sender sends it again.');
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('kind')->all(), 'Its answer is the plugin\'s nonsense, recorded as a fault.');
    }

    public function test_a_report_the_core_cannot_take_leaves_its_call_failed_and_holding_its_record(): void
    {
        $this->app->instance(PaymentReports::class, new RefusingPaymentReports);
        $plugin = $this->enable($this->placePayments());
        $charge = new PaymentCharge('unreported-charge', 'fake-ch-unreported', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'));
        $body = FakePaymentPlugin::chargeCallBody('event-unreported', $charge);
        $headers = FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp());

        $this->sendCall($plugin->id, $body, $headers)->assertStatus(204);
        $this->workCalls($plugin->id);

        $this->assertSame([IncomingWebhookState::Failed->value], DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->pluck('state')->all());
        $this->assertSame([], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('kind')->all(), 'The core\'s refusal is not the plugin\'s fault.');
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
            'scriptHosts' => [FakePaymentCompany::FIELDS_HOST],
            'frameHosts' => [FakePaymentCompany::FIELDS_HOST],
            'connectHosts' => [FakePaymentCompany::API_HOST],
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
     * @param  PluginWork  $work  What it is wanted for.
     */
    private function handed(InstalledPlugin $plugin, PluginWork $work = PluginWork::New): GuardedPaymentPlugin
    {
        $handed = $this->app->make(PluginRegistry::class)->paymentPlugin($plugin, $work);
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
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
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
        $charge = $payments->chargeSavedMethod($this->chargeRequest('charged', $token));
        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertNotNull($charge->companyReference);

        return $charge;
    }

    /**
     * A reference of the test's own, of the shape of the system's own ids. Random hex now and then reads as
     * a card's number, which no reference may hold, so one that does is drawn again; the reference and the
     * key made from it are both references.
     *
     * @param  string  $stem  What it is for.
     */
    private function reference(string $stem): string
    {
        do {
            $reference = $stem.'-'.bin2hex(random_bytes(8));
        } while (! PaymentFields::isReference($reference) || ! PaymentFields::isReference('key-'.$reference));

        return $reference;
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

        return new PaymentRefundRequest($reference, 'key-'.$reference, $charge->reference, (string) $charge->companyReference, new Money($amount, 'USD'), $charge->amount);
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
        return new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), $saveMethod, 'Dues', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12)));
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
        $start = $payments->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);

        return new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, $saveMethod, 'Dues', ['checkout' => $start->companyReference, 'testOutcome' => 'succeeded'], $start->companyReference);
    }
}
