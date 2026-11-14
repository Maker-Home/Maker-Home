<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\ProviderState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Enums\Payments\PaymentsRemovalState;
use App\Models\Payments\Charge;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledProvider;
use App\Support\Payments\ChargeOrder;
use App\Support\Payments\HandOverOrdered;
use App\Support\Payments\SavedMethodFollowUps;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The saved methods (docs/design.md PAY-3, PAY-9, PAY-46 to PAY-48, INT-13, INT-15, MEM-14): one at a
 * time for a person, saved where none is, replaced in one step with the old one's removal at its own
 * provider ordered and carried out by the worker; a provider that is closing saves nothing new and still
 * charges what it has; a provider that keeps one is not switched off; methods handed over between
 * companies become the saved ones once the new company says it holds them; a merge leaves the person kept
 * one; and the development provider's saved method is charged through the worker.
 */
final class PaymentMethodsTest extends PaymentsTestCase
{
    public function test_a_method_is_saved_once_and_replaced_in_one_step_with_the_old_one_removed_at_its_own_provider(): void
    {
        $first = $this->fakeProvider();
        $second = $this->fakeProvider();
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
        $this->assertSame($second->recordId, $replaced->provider_id, 'Each method stays with the provider that gave it.');
        $this->assertArrayHasKey($old->token, $this->company->methods);

        $this->work();

        $this->assertArrayNotHasKey($old->token, $this->company->methods, 'The old one is removed at its own provider.');
        $this->assertSame(PaymentsRemovalState::Done, $this->stored(MethodRemoval::class)->where('payment_method_id', $saved->id)->sole()->state);
        $this->assertSame(1, $this->stored(PaymentMethod::class)->where('person_id', $person->id)->whereNotNull('saved_at')->whereNull('ended_at')->count());
    }

    public function test_a_removal_whose_answer_is_lost_is_sent_again_and_a_removed_method_is_charged_no_more(): void
    {
        $provider = $this->fakeProvider();
        $person = $this->people->person();
        $method = $this->savedFake($person, $provider);
        $this->script->misbehave($provider->name(), 'removeMethod', 'throw');

        $this->app->make(PaymentMethods::class)->remove($method);
        $this->work();
        $removal = $this->stored(MethodRemoval::class)->where('payment_method_id', $method->id)->sole();
        $this->assertSame(PaymentsRemovalState::Sending, $removal->state);

        $this->script->misbehave($provider->name(), 'removeMethod', 'none');
        $this->travel(700)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsRemovalState::Done, $this->stored(MethodRemoval::class)->whereKey($removal->id)->sole()->state);
        $this->assertNull($this->app->make(PaymentMethods::class)->savedFor($person));
        $refused = DB::transaction(fn (): Charge|Refusal => $this->app->make(Charger::class)->chargeSavedMethod(new ChargeOrder($person, $this->app->make(LedgerReader::class)->linesOf($this->ledgerRows->invoice($person, [100])), PaymentsChargeOrigin::Renewal, 'Dues', false)));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NoSavedMethod, $refused->code);
    }

    public function test_a_closing_provider_saves_nothing_new_and_still_charges_what_it_has(): void
    {
        $provider = $this->fakeProvider();
        $person = $this->people->person();
        $this->savedFake($person, $provider);
        $closing = $this->enable($provider->name(), ProviderState::Closing);

        $refused = $this->app->make(PaymentMethods::class)->save($this->people->person(), $closing, $this->fakeMethod());
        $charge = $this->payments->charge($this->ledgerRows->invoice($person, [1000]));
        $this->work();

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::ProviderNotOffered, $refused->code);
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
    }

    public function test_a_provider_that_keeps_a_saved_method_or_a_charge_not_settled_is_not_switched_off(): void
    {
        $provider = $this->fakeProvider();
        $person = $this->people->person();
        $method = $this->savedFake($person, $provider);
        $administration = $this->app->make(ProviderAdministration::class);
        $off = fn (InstalledProvider $one): InstalledProvider|Refusal => DB::transaction(fn (): InstalledProvider|Refusal => $administration->changeState($this->installed($one->name()), ProviderState::Off));

        $refused = $off($provider);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('1 saved payment methods', $refused->message.' '.$refused->devMessage);

        $this->app->make(PaymentMethods::class)->remove($method);
        $refusedForRemoval = $off($provider);
        $this->assertInstanceOf(Refusal::class, $refusedForRemoval, 'A removal not yet done keeps it on.');
        $this->work();
        $this->assertInstanceOf(InstalledProvider::class, $off($provider));
    }

    public function test_methods_handed_over_become_the_saved_ones_once_the_new_company_holds_them(): void
    {
        $old = $this->fakeProvider();
        $receiving = $this->fakeProvider();
        $person = $this->people->person();
        $other = $this->people->person();
        $method = $this->savedFake($person, $old);
        $kept = $this->savedFake($other, $old);
        $oldToken = $this->app->make(PaymentMethods::class)->tokenOf($method);
        $newToken = 'fake-pm-succeeded-handed'.bin2hex(random_bytes(3));
        $this->company->handedOver[$newToken] = new PaymentSavedMethod($newToken, PaymentMethodKind::Card, 'Fake', '1881', 3, (int) now()->addYears(5)->format('Y'));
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
        $this->assertSame([$receiving->recordId, '1881', $method->id], [$saved->provider_id, $saved->last_four, $saved->handed_over_from_id]);
        $this->assertSame(PaymentsMethodEnd::HandedOver, $this->stored(PaymentMethod::class)->whereKey($method->id)->sole()->end_reason);
        $this->assertSame($kept->id, $this->app->make(PaymentMethods::class)->savedFor($other)?->id, 'A method the new company does not hold is given up, and the old one stays.');
        $this->assertSame(PaymentsMethodEnd::NotHeld, $this->stored(PaymentMethod::class)->where('handed_over_from_id', $kept->id)->sole()->end_reason);
    }

    public function test_a_hand_over_to_a_provider_that_does_not_take_one_is_refused(): void
    {
        $receiving = $this->fakeProvider(['abilities' => [PaymentProviderAbility::ChargesSavedMethod->value]]);

        $refused = $this->app->make(PaymentMethods::class)->orderHandOver($receiving, [['oldToken' => 'fake-pm-a-b', 'newToken' => 'fake-pm-c-d']]);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::ProviderNotOffered, $refused->code);
    }

    public function test_a_merge_of_two_people_each_with_a_saved_method_leaves_the_person_kept_their_own(): void
    {
        $provider = $this->fakeProvider();
        $kept = $this->people->person();
        $merged = $this->people->person();
        $keptMethod = $this->savedFake($kept, $provider);
        $mergedMethod = $this->savedFake($merged, $provider);
        $charge = $this->payments->charge($this->ledgerRows->invoice($merged, [300]));

        $result = DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertNotInstanceOf(Refusal::class, $result);
        $this->assertSame($keptMethod->id, $this->app->make(PaymentMethods::class)->savedFor($kept)?->id);
        $ended = $this->stored(PaymentMethod::class)->whereKey($mergedMethod->id)->sole();
        $this->assertSame([PaymentsMethodEnd::Merged, $kept->id], [$ended->end_reason, $ended->person_id]);
        $this->assertSame($kept->id, $this->stored(Charge::class)->whereKey($charge->id)->sole()->person_id);
        $this->assertSame(1, $this->stored(MethodRemoval::class)->where('payment_method_id', $mergedMethod->id)->count());
    }

    public function test_the_development_provider_s_saved_method_is_charged_through_the_worker(): void
    {
        $provider = $this->sampleProvider();
        $person = $this->people->person();
        $this->payments->savedMethod($person, $provider, $this->checkoutMethod($provider));
        $invoice = $this->ledgerRows->invoice($person, [2200]);
        $charge = $this->payments->charge($invoice);

        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }
}
