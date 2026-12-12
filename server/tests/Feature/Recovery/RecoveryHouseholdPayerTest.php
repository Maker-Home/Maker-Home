<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\People\HouseholdRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Recovery\RecoveryNotices;
use App\Support\Notifications\NotificationTarget;
use Illuminate\Support\Facades\DB;

/**
 * An unpaid invoice of a household, and the case opened for it, after a change of the household's payer
 * (docs/design.md MEM-2, R207, R245, R292, D218): who pays it is read from the household's present payer,
 * and nothing written is rewritten. The new payer is told from the next step on and given a link of their
 * own, which works; the link sent to the former payer stops working; a retry tries the new payer's saved
 * method; each person's own lists follow; and an invoice of the former payer's own stays theirs.
 */
final class RecoveryHouseholdPayerTest extends RecoveryTestCase
{
    public function test_a_household_s_open_case_follows_its_new_payer_from_the_next_step_on(): void
    {
        $family = $this->fixture->family();
        [$former, $new] = [$family['payer'], $family['adult']];
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($former, 'tryAgainLater', InvoiceLineType::MembershipTerm, $family['membership']->public_id);
        $this->assertSame(PaymentsChargeState::Failed, $charge->state);
        $case = $this->openCase($invoice, $charge);
        $this->runSteps();
        $oldSecret = $this->secretOf($this->sentTo(RecoveryNotices::PAYMENT_FAILED, $former)[0]);
        $newMethod = $this->savedFake($new, $this->plugin, 'succeeded');

        $this->changePayer($family['household'], $new);

        $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $oldSecret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused')
            ->assertJsonPath('error.message', 'This link does not work. It may have expired or already been used.');
        $this->assertSame($new->id, $this->app->make(LedgerReader::class)->view($invoice)->payer->id);
        $this->assertSame([$former->id, $former->id], [$this->stored(Invoice::class)->whereKey($invoice->id)->sole()->payer_person_id, $case->refresh()->payer_person_id], 'Nothing written is rewritten.');

        $this->travel(3)->days();
        $this->runSteps();
        $this->assertSame([], $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $former), 'The former payer is told nothing more.');
        $told = $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $new);
        $this->assertNotSame([], $told, 'The new payer is told from the next step on.');
        $token = $this->exchanged($this->secretOf($told[0]));
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $token)->assertStatus(200)->assertJsonPath('payer.id', $new->public_id);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $token)->assertStatus(200)->assertJsonPath('id', $invoice->public_id);

        $this->runRetries();

        $retries = array_values(array_filter($this->chargesOf($case), static fn (Charge $retry): bool => $retry->origin === PaymentsChargeOrigin::RecoveryRetry));
        $this->assertCount(1, $retries);
        $this->assertSame([$new->id, $newMethod->id, PaymentsChargeState::Succeeded], [$retries[0]->person_id, $retries[0]->payment_method_id, $retries[0]->state], 'The retry tries the new payer\'s saved method.');
        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($case));
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame($new->id, $this->stored(Payment::class)->where('reference', $retries[0]->public_id)->sole()->payer_person_id, 'The new payer paid it.');
    }

    public function test_each_person_s_own_lists_follow_and_an_invoice_of_the_former_payer_s_own_stays_theirs(): void
    {
        $family = $this->fixture->family();
        [$former, $new] = [$family['payer'], $family['adult']];
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($former, 'neverWorks', InvoiceLineType::MembershipTerm, $family['membership']->public_id);
        $case = $this->openCase($invoice, $charge);
        $own = $this->ledgerRows->invoice($former, [900], InvoiceLineType::ClassSeat, forId: $this->unknownId()->value);

        $this->changePayer($family['household'], $new);

        [, $asFormer] = $this->signedIn(person: $former);
        [, $asNew] = $this->signedIn(person: $new);
        $this->callOperation('GET', '/api/v1/people/'.$former->public_id.'/recoveryCases', headers: $asFormer)->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/people/'.$new->public_id.'/recoveryCases', headers: $asNew)->assertStatus(200)->assertJsonPath('items.0.id', $case->public_id);
        $formerInvoices = $this->callOperation('GET', '/api/v1/people/'.$former->public_id.'/invoices', headers: $asFormer)->assertStatus(200);
        $newInvoices = $this->callOperation('GET', '/api/v1/people/'.$new->public_id.'/invoices', headers: $asNew)->assertStatus(200);
        $this->assertSame([$own->public_id], array_column((array) $formerInvoices->json('items'), 'id'), 'The former payer\'s own invoice stays theirs, and the household\'s is no longer theirs to pay.');
        $this->assertSame([$invoice->public_id], array_column((array) $newInvoices->json('items'), 'id'), 'The household\'s invoice is the new payer\'s to pay.');
        $this->assertSame(2500, $this->app->make(LedgerReader::class)->balance($new)->owed->amount);
        $this->assertSame(900, $this->app->make(LedgerReader::class)->balance($former)->owed->amount);
        $this->assertSame($former->id, $this->app->make(LedgerReader::class)->view($own)->payer->id);
    }

    /**
     * Make another of a household's people its payer, as the operation does.
     *
     * @param  Household  $household  The household.
     * @param  Person  $payer  The new payer.
     */
    private function changePayer(Household $household, Person $payer): void
    {
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(HouseholdRepository::class)->changePayer($household, $payer)));
    }

    /**
     * The secret of the link a message carries.
     *
     * @param  NotificationTarget  $message  The message.
     */
    private function secretOf(NotificationTarget $message): string
    {
        return substr((string) ($message->secrets['payLink'] ?? ''), strlen(self::FRONTEND.RecoveryNotices::LINK_PATH.'?'.RecoveryNotices::LINK_QUERY.'='));
    }

    /**
     * The headers of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    private function exchanged(string $secret): array
    {
        $response = $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }
}
