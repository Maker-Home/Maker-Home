<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Enums\Payments\PaymentsRemovalState;
use App\Models\Payments\Charge;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\ChargeOrder;
use App\Support\Payments\HandOverOrdered;
use App\Support\Payments\PaymentsSettings;
use App\Support\Payments\SavedMethodFollowUps;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * The saved methods (docs/design.md PAY-3, PAY-9, PAY-46 to PAY-48, INT-13, INT-15, MEM-14): one at a
 * time for a person, saved where none is, replaced in one step with the old one's removal at its own
 * payment company ordered and carried out by the worker; a plugin with every column of the payment
 * settings at No still charges what it keeps, and one that is off saves nothing; a plugin that keeps one
 * is not switched off; methods handed over between
 * companies become the saved ones once the new company says it holds them; a merge leaves the person kept
 * one; and the development plugin's saved method is charged through the worker.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class PaymentMethodsTest extends PaymentsTestCase
{
    public function test_a_method_is_saved_once_and_replaced_in_one_step_with_the_old_one_removed_at_its_own_payment_company(): void
    {
        $first = $this->fakePlugin();
        $second = $this->fakePlugin();
        $person = $this->people->person();
        $told = [];
        $this->app->make(SavedMethodFollowUps::class)->add('test', static function (PaymentMethod $method) use (&$told): void {
            $told[] = $method->public_id;
        });
        $methods = $this->app->make(PaymentMethods::class);
        $old = $this->fakeMethod();

        $saved = $methods->save($person, $first, $old);
        $again = $methods->save($person, $first, $this->fakeMethod());
        $this->assertInstanceOf(PaymentMethod::class, $saved);
        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::MethodAlreadySaved, $again->code);

        $replaced = $methods->replace($person, $second, $this->fakeMethod());
        $this->assertInstanceOf(PaymentMethod::class, $replaced);
        $this->assertSame($replaced->id, $methods->savedFor($person)?->id);
        $this->assertSame([$saved->public_id, $replaced->public_id], $told);
        $ended = $this->stored(PaymentMethod::class)->whereKey($saved->id)->sole();
        $this->assertSame(PaymentsMethodEnd::Replaced, $ended->end_reason);
        $this->assertSame($second->recordId, $replaced->plugin_id, 'Each method stays with the plugin that gave it.');
        $this->assertArrayHasKey($old->token, $this->provider->methods);

        $this->work();

        $this->assertArrayNotHasKey($old->token, $this->provider->methods, 'The old one is removed at its own payment company.');
        $this->assertSame(PaymentsRemovalState::Done, $this->stored(MethodRemoval::class)->where('payment_method_id', $saved->id)->sole()->state);
        $this->assertSame(1, $this->stored(PaymentMethod::class)->where('person_id', $person->id)->whereNotNull('saved_at')->whereNull('ended_at')->count());
    }

    public function test_a_removal_whose_answer_is_lost_is_sent_again_and_a_removed_method_is_charged_no_more(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->savedFake($person, $plugin);
        $this->script->misbehave($plugin->name(), 'deletePaymentMethod', 'throw');

        $this->app->make(PaymentMethods::class)->remove($method);
        $this->work();
        $removal = $this->stored(MethodRemoval::class)->where('payment_method_id', $method->id)->sole();
        $this->assertSame(PaymentsRemovalState::Sending, $removal->state);

        $this->script->misbehave($plugin->name(), 'deletePaymentMethod', 'none');
        $this->travel(700)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsRemovalState::Done, $this->stored(MethodRemoval::class)->whereKey($removal->id)->sole()->state);
        $this->assertNull($this->app->make(PaymentMethods::class)->savedFor($person));
        $refused = DB::transaction(fn (): Charge|Refusal => $this->app->make(Charger::class)->chargeSavedPaymentMethod(new ChargeOrder($person, $this->app->make(LedgerReader::class)->linesOf($this->ledgerRows->invoice($person, [100])), PaymentsChargeOrigin::Renewal, 'Dues', false)));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NoSavedMethod, $refused->code);
    }

    public function test_a_plugin_with_every_column_at_no_still_charges_what_it_keeps_and_one_that_is_off_saves_nothing(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->person();
        $this->savedFake($person, $plugin);
        GivenPaymentPluginUses::remove($this->settings, $plugin);
        $off = $this->fakePlugin([], PluginState::Off);

        $refused = $this->app->make(PaymentMethods::class)->save($this->people->person(), $off, $this->fakeMethod());
        $charge = $this->payments->charge($this->ledgerRows->invoice($person, [1000]));
        $this->work();

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::PluginNotOffered, $refused->code);
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
    }

    public function test_a_plugin_that_keeps_a_saved_method_or_a_charge_not_settled_is_not_switched_off(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->savedFake($person, $plugin);
        GivenPaymentPluginUses::remove($this->settings, $plugin);
        $administration = $this->app->make(PluginAdministration::class);
        $off = fn (InstalledPlugin $one): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeState($this->installed($one->name()), PluginState::Off));

        $refused = $off($plugin);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('1 saved payment methods', $refused->message.' '.$refused->devMessage);

        $this->app->make(PaymentMethods::class)->remove($method);
        $refusedForRemoval = $off($plugin);
        $this->assertInstanceOf(Refusal::class, $refusedForRemoval, 'A removal not yet done keeps it on.');
        $this->work();
        $this->assertInstanceOf(InstalledPlugin::class, $off($plugin));
    }

    public function test_methods_handed_over_become_the_saved_ones_once_the_new_company_holds_them(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $person = $this->people->person();
        $other = $this->people->person();
        $method = $this->savedFake($person, $old);
        $kept = $this->savedFake($other, $old);
        $oldToken = $this->app->make(PaymentMethods::class)->tokenOf($method);
        $newToken = 'fake-pm-succeeded-handed'.bin2hex(random_bytes(3));
        $this->provider->handedOver[$newToken] = new SavedPaymentMethod($newToken, PaymentMethodType::Card, 'Other', $method->last_four, $method->expiry_month, $method->expiry_year);
        $missing = 'fake-pm-succeeded-missing'.bin2hex(random_bytes(3));
        $notThere = 'fake-pm-succeeded-nowhere'.bin2hex(random_bytes(3));

        $ordered = $this->app->make(PaymentMethods::class)->orderHandOver($receiving, [
            ['oldToken' => $oldToken, 'newToken' => $newToken],
            ['oldToken' => 'not-a-token-we-hold-'.bin2hex(random_bytes(4)), 'newToken' => $missing],
            ['oldToken' => $this->app->make(PaymentMethods::class)->tokenOf($kept), 'newToken' => $notThere],
        ]);
        $this->assertInstanceOf(HandOverOrdered::class, $ordered);
        $this->assertSame([2, [1]], [$ordered->ordered, $ordered->unmatched]);
        $this->assertSame($method->id, $this->app->make(PaymentMethods::class)->savedFor($person)?->id, 'The old one is the saved one until the new company says it holds the new.');

        $this->work();

        $saved = $this->stored(PaymentMethod::class)->where('person_id', $person->id)->whereNotNull('saved_at')->whereNull('ended_at')->sole();
        $this->assertSame([$receiving->recordId, 'Other', $method->id], [$saved->plugin_id, $saved->brand, $saved->handed_over_from_id]);
        $this->assertSame(PaymentsMethodEnd::HandedOver, $this->stored(PaymentMethod::class)->whereKey($method->id)->sole()->end_reason);
        $this->assertSame($kept->id, $this->app->make(PaymentMethods::class)->savedFor($other)?->id, 'The old one stays while the new company does not hold the new.');
        $waiting = $this->stored(PaymentMethod::class)->where('handed_over_from_id', $kept->id)->sole();
        $this->assertSame([null, null], [$waiting->saved_at, $waiting->ended_at], 'A method the new company does not hold yet waits: it may still be bringing them in.');

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->provider->handedOver[$notThere] = new SavedPaymentMethod($notThere, PaymentMethodType::Card, 'Fake', $kept->last_four, $kept->expiry_month, $kept->expiry_year);
        $this->settle();
        $this->work();
        $this->assertSame($waiting->id, $this->app->make(PaymentMethods::class)->savedFor($other)?->id, 'Read again on the next run, it is held and becomes the saved one.');
    }

    #[Group('slow')]
    public function test_a_handed_over_method_never_held_at_its_new_company_is_given_up_only_past_the_setting_s_age(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->savedFake($person, $old);
        $log = $this->recordedLog();
        $ordered = $this->app->make(PaymentMethods::class)->orderHandOver($receiving, [['oldToken' => $this->app->make(PaymentMethods::class)->tokenOf($method), 'newToken' => 'fake-pm-succeeded-never'.bin2hex(random_bytes(3))]]);
        $this->assertInstanceOf(HandOverOrdered::class, $ordered);

        $this->work();
        $this->travel(PaymentsSettings::DEFAULT_HAND_OVER_GIVE_UP_AFTER_SECONDS - 60)->seconds();
        $this->settle();
        $this->work();
        $waiting = $this->stored(PaymentMethod::class)->where('handed_over_from_id', $method->id)->sole();
        $this->assertNull($waiting->ended_at);
        $this->assertFalse($log->has('error', 'A handed-over method was never held at its new payment company, and is given up'));

        $this->travel(120)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsMethodEnd::NotHeld, $this->stored(PaymentMethod::class)->whereKey($waiting->id)->sole()->end_reason);
        $this->assertSame($method->id, $this->app->make(PaymentMethods::class)->savedFor($person)?->id);
        $this->assertTrue($log->has('error', 'A handed-over method was never held at its new payment company, and is given up'));
    }

    public function test_a_hand_over_to_a_plugin_that_does_not_take_one_is_refused(): void
    {
        $receiving = $this->fakePlugin(['abilities' => [PaymentAbility::ChargesPaymentMethods->value]]);

        $refused = $this->app->make(PaymentMethods::class)->orderHandOver($receiving, [['oldToken' => 'fake-pm-a-b', 'newToken' => 'fake-pm-c-d']]);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::PluginNotOffered, $refused->code);
    }

    public function test_a_merge_of_two_people_each_with_a_saved_method_leaves_the_person_kept_their_own(): void
    {
        $plugin = $this->fakePlugin();
        $kept = $this->people->person();
        $merged = $this->people->person();
        $keptMethod = $this->savedFake($kept, $plugin);
        $mergedMethod = $this->savedFake($merged, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($merged, [300]));

        $result = DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertNotInstanceOf(Refusal::class, $result);
        $this->assertSame($keptMethod->id, $this->app->make(PaymentMethods::class)->savedFor($kept)?->id);
        $ended = $this->stored(PaymentMethod::class)->whereKey($mergedMethod->id)->sole();
        $this->assertSame([PaymentsMethodEnd::Merged, $kept->id], [$ended->end_reason, $ended->person_id]);
        $this->assertSame($kept->id, $this->stored(Charge::class)->whereKey($charge->id)->sole()->person_id);
        $this->assertSame(1, $this->stored(MethodRemoval::class)->where('payment_method_id', $mergedMethod->id)->count());
    }

    public function test_the_development_plugin_s_saved_method_is_charged_through_the_worker(): void
    {
        $plugin = $this->samplePlugin();
        $person = $this->people->person();
        $this->payments->savedMethod($person, $plugin, $this->checkoutMethod($plugin));
        $invoice = $this->ledgerRows->invoice($person, [2200]);
        $charge = $this->payments->charge($invoice);

        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }
}
