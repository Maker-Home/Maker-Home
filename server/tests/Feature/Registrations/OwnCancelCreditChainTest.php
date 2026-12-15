<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Models\Ledger\Credit;
use App\Models\Payments\PaymentMethod;
use App\Services\Integrations\PluginAdministration;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Payments\PaymentMethods;
use App\Services\Registrations\Registrations;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * Credit from a person's own cancel down a chain and for a guardian (docs/design.md EVT-7, CERT-5,
 * PAY-10): with the plugin that took the payments switched off, a chain canceled together with
 * `cancelLinked` holds each registration's share as credit, named on each registration canceled, and a
 * guardian who paid for a child's seat is given the credit and is the one the answer is billed to.
 */
final class OwnCancelCreditChainTest extends OnItsWayTestCase
{
    public function test_a_chain_canceled_together_holds_each_registrations_share_as_credit(): void
    {
        $first = $this->program(2500);
        $safety = $this->grants($first);
        $firstSession = $this->classOf($first, 3);
        $laterSession = $this->classOf($this->program(2000, $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        foreach ([$firstSession, $laterSession] as $session) {
            $this->register($member, $session, $as)->assertStatus(201);
            $this->work();
        }
        $this->switchOff();

        $this->cancel($this->registrationOf($firstSession, $member), $as, ['cancelLinked' => true])->assertStatus(200)
            ->assertJsonPath('heldAsCredit.amount', 2500)
            ->assertJsonPath('canceled.0.heldAsCredit.amount', 2500)
            ->assertJsonPath('canceled.1.registrationId', $this->registrationOf($laterSession, $member)->public_id)
            ->assertJsonPath('canceled.1.heldAsCredit.amount', 2000);

        $this->assertSame(4500, $this->app->make(LedgerReader::class)->balance($member)->inCredit->amount);
    }

    public function test_a_guardian_who_paid_for_a_childs_seat_is_given_the_credit_and_billed_the_answer(): void
    {
        $session = $this->classOf($this->program(2500), 10);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->fixture->inGoodStanding(holder: $guardian);
        $this->savedFake($guardian, $this->plugin, 'succeeded');
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);
        [, $as] = $this->signedIn(person: $guardian);
        $this->register($guardian, $session, $as, ['attendeeIds' => [$child->public_id]])->assertStatus(201);
        $this->work();
        $this->switchOff();

        $this->cancel($this->registrationOf($session, $child), $as)->assertStatus(200)
            ->assertJsonPath('heldAsCredit.amount', 2500)
            ->assertJsonPath('canceled.0.heldAsCredit.amount', 2500);

        $this->assertSame([$guardian->id], array_map(intval(...), $this->stored(Credit::class)->whereIn('payer_person_id', [$guardian->id, $child->id])->pluck('payer_person_id')->all()), 'The credit is the guardian\'s, who paid.');
    }

    /**
     * Switch the fake payment plugin off, as an admin does once its saved methods are ended.
     */
    private function switchOff(): void
    {
        DB::transaction(function (): void {
            foreach ($this->stored(PaymentMethod::class)->where('plugin_id', $this->plugin->recordId)->whereNull('ended_at')->get() as $method) {
                $this->app->make(PaymentMethods::class)->end($method, PaymentsMethodEnd::Removed);
            }
        });
        $administration = $this->app->make(PluginAdministration::class);
        // Taken out of the payment settings first, as an admin would, so only what it still serves is asked.
        GivenPaymentPluginUses::remove($this->settings, $this->plugin);
        $changed = DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeState($this->installed($this->plugin->name()), PluginState::Off));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);
        foreach ([Registrations::class, RefundOrders::class] as $holder) {
            $this->app->forgetInstance($holder);
        }
    }
}
