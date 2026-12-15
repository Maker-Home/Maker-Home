<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Items\SendDonationReceipt;
use App\Models\Items\Item;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Registrations\Registration;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Services\Registrations\Registrations;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RateLimits\GuessesCountedOnce;

/**
 * A member's registration with a discount code and a donation (docs/design.md PAY-17, PAY-18, EVT-3,
 * EVT-40, SEC-7): the code is priced by the one price quote over every seat and materials fee of the call,
 * and the charge and the invoice agree to the minor unit; a code that takes the whole price confirms at once
 * and claims its use; a wrong code is one answer, written as a refused credential against the address and
 * counted once, as a failure of the class, by person, and a real one that takes nothing off is not written;
 * a failed charge frees the use, also where the call's first registration cost
 * nothing, and leaves nothing owed of the donation, while a use that left every seat costing nothing is kept; a confirmed registration canceled keeps the use; the donation
 * is one more line no code takes anything off, whose receipt follows the payment; and a call with an event
 * walk-in code is held to the total with both. A member's credit comes off after the code, the donation line
 * included, and the card is charged the rest, which the call is held to (PAY-32). The clock stands still, at
 * the base's noon.
 */
final class RegisterWithCodeAndDonationTest extends WalkInsTestCase
{
    use GuessesCountedOnce;

    private PricingFixture $pricing;

    private ItemFixture $items;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->items = $this->app->make(ItemFixture::class);
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->app->forgetInstance(Registrations::class);
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::Donation, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        // The totals here are untaxed, and the table of which class each type of line is in is shared by
        // the run, so every type is put in no class, whatever an earlier test put it in.
        $table = $this->app->make(TaxTable::class);
        foreach (InvoiceLineType::cases() as $type) {
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
        }
    }

    public function test_a_code_takes_its_share_off_the_seat_and_the_fee_and_the_charge_and_the_invoice_agree(): void
    {
        $member = $this->member();
        $session = $this->twoPriceClass(member: 3000, nonmember: 4500, materials: 800);
        $code = $this->pricing->shareCode();

        $made = $this->registerWith($member, $session, null, ['code' => strtolower($code->code)])->assertStatus(201)
            ->assertJsonPath('registrations.0.state', 'awaitingPayment')->assertJsonPath('charge.amount.amount', 2850);

        $registration = $this->registrationOf($made);
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $this->assertSame(2850, $this->app->make(LedgerReader::class)->view($invoice)->total(), 'The invoice says what the charge says.');
        $this->assertSame(2850, $this->stored(Charge::class)->where('public_id', $made->json('charge.id'))->sole()->amount);
        $this->assertSame(1, $this->claimsOf($code), 'The use is claimed as the charge is ordered.');
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);
    }

    public function test_a_code_that_takes_the_whole_price_confirms_at_once_with_no_charge_and_claims_the_use(): void
    {
        $member = $this->member();
        $session = $this->openClass(seats: 3, member: 2500);
        $code = $this->pricing->shareCode(shareOffMillionths: 1_000_000);

        $this->registerWith($member, $session, null, ['code' => $code->code])->assertStatus(201)
            ->assertJsonPath('registrations.0.state', 'confirmed')->assertJsonPath('charge', null);

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame(1, $this->claimsOf($code));
    }

    public function test_a_wrong_code_is_refused_written_once_and_counted_once_by_person_and_past_the_number_is_over_limit(): void
    {
        $member = $this->member();
        $session = $this->openClass(seats: 3);
        $ended = $this->pricing->endedCode($this->fixture->day(-20), $this->fixture->day(-10));
        $free = $this->openClass(seats: 3, nonmember: 0, member: 0);
        $right = $this->pricing->shareCode()->code;
        $address = $this->countGuessesOf(RateLimitClass::SignedInMember);

        $written = $this->badCredentialsOf($address);
        $this->registerWith($member, $free, null, ['code' => $right])->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $free->id)->count(), 'A real code that takes nothing off is refused.');
        $this->assertSame($written, $this->badCredentialsOf($address), 'A real code that takes nothing off is no guess, and is not written as one.');
        $unknown = $this->registerWith($member, $session, null, ['code' => 'NO-SUCH-CODE'])->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $over = $this->registerWith($member, $session, null, ['code' => $ended->code])->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $this->assertSame($unknown->json('error'), $over->json('error'), 'A guess learns nothing of which.');
        $this->travel(1)->minutes();

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->registerWith($member, $session, null, ['code' => 'ANOTHER-GUESS']),
            [422, 'codeRefused'],
            fn (): TestResponse => $this->registerWith($member, $session, null, ['code' => $right]),
            201,
            'ANOTHER-GUESS',
            fn (): int => $this->stored(Registration::class)->where('session_id', $session->id)->count() + $this->stored(Charge::class)->where('person_id', $member->id)->count(),
            fn (): TestResponse => $this->registerWith($this->member(), $session, null, ['code' => $right]),
        );
    }

    public function test_a_refused_code_is_written_as_a_guess_by_the_one_rule_every_operation_that_takes_a_code_follows(): void
    {
        $member = $this->member();
        $session = $this->openClass(seats: 3);
        $address = $this->countGuessesOf(RateLimitClass::SignedInMember);

        $this->assertCodesRecordedByTheOneRule(
            $address,
            fn (string $code): TestResponse => $this->registerWith($member, $session, null, ['code' => $code]),
            ['NO-SUCH-CODE', $this->pricing->endedCode($this->fixture->day(-20), $this->fixture->day(-10))->code, $this->pricing->shareCode(forPerson: $this->member())->code],
            $this->pricing->shareCode(type: InvoiceLineType::PlanChangeCharge)->code,
        );
    }

    public function test_a_failed_charge_frees_the_use_and_voids_the_donation_so_nothing_is_owed(): void
    {
        $member = $this->member('neverWorks');
        $session = $this->openClass(seats: 3);
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $gift = $this->items->donation(once: null, monthly: null);

        $made = $this->registerWith($member, $session, null, ['code' => $code->code, 'donation' => $this->donation($gift, 1000)])->assertStatus(201);
        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->where('public_id', $made->json('charge.id'))->sole()->state);
        $registration = $this->stored(Registration::class)->whereKey($this->registrationOf($made)->id)->sole();
        $this->assertNotNull($registration->canceled_at);
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->where('type', InvoiceLineType::Donation->value)->sole();
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->where('type', 'void')->count());
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'Nothing is owed, the donation included.');

        $this->registerWith($this->member(), $session, null, ['code' => $code->code])->assertStatus(201);
    }

    public function test_a_failed_charge_frees_the_use_where_the_first_registration_costs_nothing_and_is_confirmed_at_once(): void
    {
        $session = $this->openClass(seats: 5, nonmember: 4000, member: 0);
        $guardian = $this->household('neverWorks');
        $code = $this->pricing->shareCode(usesAllowed: 1);

        $made = $this->registerWith($guardian['guardian'], $session, null, ['attendeeIds' => [$guardian['minor']->public_id], 'code' => $code->code])->assertStatus(201)
            ->assertJsonPath('charge.amount.amount', 3000);
        $this->work();

        $this->assertNotNull($this->stored(Registration::class)->where('public_id', $made->json('registrations.0.id'))->sole()->confirmed_at, 'The guardian\'s free seat stands.');
        $this->assertNotNull($this->stored(Registration::class)->where('public_id', $made->json('registrations.1.id'))->sole()->canceled_at, 'The child\'s unpaid seat is canceled.');
        $other = $this->household('succeeded');
        $this->registerWith($other['guardian'], $session, null, ['attendeeIds' => [$other['minor']->public_id], 'code' => $code->code])->assertStatus(201)
            ->assertJsonPath('charge.amount.amount', 3000);
    }

    public function test_a_use_that_left_every_seat_costing_nothing_is_kept_though_the_donations_charge_fails(): void
    {
        $session = $this->openClass(seats: 5, nonmember: 4000, member: 2500);
        $guardian = $this->household('neverWorks');
        $code = $this->pricing->shareCode(shareOffMillionths: 1_000_000, usesAllowed: 1);
        $gift = $this->items->donation(once: null, monthly: null);

        $made = $this->registerWith($guardian['guardian'], $session, null, ['attendeeIds' => [$guardian['minor']->public_id], 'code' => $code->code, 'donation' => $this->donation($gift, 1000)])->assertStatus(201)
            ->assertJsonPath('charge.amount.amount', 1000)->assertJsonPath('registrations.0.state', 'confirmed')->assertJsonPath('registrations.1.state', 'confirmed');
        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->where('public_id', $made->json('charge.id'))->sole()->state);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($this->stored(Invoice::class)->whereKey($this->registrationOf($made)->invoice_id)->sole())->owed(), 'The donation is voided.');
        $this->registerWith($this->member(), $session, null, ['code' => $code->code])->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
    }

    public function test_a_confirmed_registration_canceled_keeps_the_use(): void
    {
        $member = $this->member();
        $session = $this->openClass(seats: 3);
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $made = $this->registerWith($member, $session, null, ['code' => $code->code])->assertStatus(201);
        $this->work();
        $registration = $this->registrationOf($made);
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], [...$this->signedIn(person: $member)[1], 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])->assertStatus(200);

        $this->registerWith($this->member(), $session, null, ['code' => $code->code])->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
    }

    public function test_a_donation_line_is_added_not_discounted_and_its_receipt_follows_the_payment(): void
    {
        $member = $this->member();
        $session = $this->openClass(seats: 3, member: 2500);
        $code = $this->pricing->shareCode();
        $gift = $this->items->donation(once: null, monthly: null);

        $made = $this->registerWith($member, $session, null, ['code' => $code->code, 'donation' => $this->donation($gift, 1000)])->assertStatus(201)
            ->assertJsonPath('charge.amount.amount', 2875);

        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $this->registrationOf($made)->invoice_id)->orderBy('position')->get();
        $this->assertSame([InvoiceLineType::ClassSeat, InvoiceLineType::Donation], array_map(static fn (InvoiceLine $line): InvoiceLineType => $line->type, array_values($lines->all())));
        $donation = $lines[1];
        $this->assertInstanceOf(InvoiceLine::class, $donation);
        $this->assertSame($gift->public_id, $donation->for_record);
        $this->assertSame(1000, $this->app->make(LedgerReader::class)->figures([$donation->id])[$donation->id]->total, 'No code takes anything off a donation.');
        $this->work();
        $this->assertSame(1, $this->receiptsFor($donation->public_id), 'The donation\'s receipt follows the payment.');
    }

    public function test_a_donation_price_no_one_may_give_is_an_unknown_reference_and_nothing_is_written(): void
    {
        $member = $this->member();
        $session = $this->openClass(seats: 3);
        $forMembers = $this->items->donation(once: null, takenBy: ItemTakenBy::MembersInGoodStanding);

        $this->registerWith($member, $session, null, ['donation' => $this->donation($forMembers, 1000)])->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['donation.itemPriceId']]]);

        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_a_walk_in_codes_expected_total_is_held_to_the_total_with_the_code_and_the_donation(): void
    {
        $session = $this->openClass(seats: 5, member: 2500);
        $member = $this->member();
        $walkIn = $this->code($session);
        $code = $this->pricing->shareCode();
        $gift = $this->items->donation(once: null, monthly: null);
        $both = ['code' => $code->code, 'donation' => $this->donation($gift, 500)];

        $this->registerWith($member, $session, $walkIn, [...$both, 'expectedTotal' => ['amount' => 2500, 'currency' => self::CURRENCY]])->assertStatus(409)
            ->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 2375);
        $this->assertSame(0, $this->claimsOf($code), 'A refused call claims nothing.');

        $this->registerWith($member, $session, $walkIn, [...$both, 'expectedTotal' => ['amount' => 2375, 'currency' => self::CURRENCY]])->assertStatus(201)
            ->assertJsonPath('charge.amount.amount', 2375);
    }

    public function test_credit_comes_off_the_total_with_the_code_and_the_donation_and_the_card_pays_the_rest(): void
    {
        $session = $this->openClass(seats: 5, member: 2500);
        $member = $this->member();
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($member, new Money(1000, self::CURRENCY), 'A sample credit.')));
        $code = $this->pricing->shareCode();
        $gift = $this->items->donation(once: null, monthly: null);
        $both = ['code' => $code->code, 'donation' => $this->donation($gift, 500)];

        $this->registerWith($member, $session, null, [...$both, 'expectedTotal' => ['amount' => 2375, 'currency' => self::CURRENCY]])->assertStatus(409)
            ->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 1375);
        $made = $this->registerWith($member, $session, null, [...$both, 'expectedTotal' => ['amount' => 1375, 'currency' => self::CURRENCY]])->assertStatus(201)
            ->assertJsonPath('charge.amount.amount', 1375);

        $invoice = $this->stored(Invoice::class)->whereKey($this->registrationOf($made)->invoice_id)->sole();
        $this->assertSame([2375, 1375], [$this->app->make(LedgerReader::class)->view($invoice)->total(), $this->app->make(LedgerReader::class)->view($invoice)->owed()], 'The credit paid part of the discounted seat and the donation.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member));
    }

    /**
     * A guardian who is a member in good standing, with a saved method whose charges end as a word chooses,
     * and their child of fifteen, a nonmember, both having signed the agreement.
     *
     * @param  string  $word  How the guardian's charges end.
     * @return array{guardian: Person, minor: Person}
     */
    private function household(string $word): array
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->fixture->inGoodStanding(holder: $guardian);
        $this->savedFake($guardian, $this->plugin, $word);
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);

        return ['guardian' => $guardian, 'minor' => $child];
    }

    /**
     * The donation field of a call, toward a donation item's price paid once at an amount chosen.
     *
     * @param  Item  $item  The donation item.
     * @param  int  $amount  The amount given, in minor units.
     * @return array<string, mixed>
     */
    private function donation(Item $item, int $amount): array
    {
        return ['itemPriceId' => $this->items->term($item, ItemPriceTerm::Once)->public_id, 'amount' => ['amount' => $amount, 'currency' => self::CURRENCY]];
    }

    /**
     * The first registration an answer made.
     *
     * @param  TestResponse<Response>  $made  The answer.
     */
    private function registrationOf(TestResponse $made): Registration
    {
        return $this->stored(Registration::class)->where('public_id', (string) $made->json('registrations.0.id'))->sole();
    }

    /**
     * How many claims of a code are not released.
     *
     * @param  DiscountCode  $code  The code.
     */
    private function claimsOf(DiscountCode $code): int
    {
        return DB::table('discount_redemptions')->where('discount_code_id', $code->id)->whereNull('released_at')->count();
    }

    /**
     * How many receipts of a donation are on the job queue for one line.
     *
     * @param  string  $lineId  The line's public id.
     */
    private function receiptsFor(string $lineId): int
    {
        $found = 0;
        foreach (DB::table('jobs')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendDonationReceipt::class]]) : null;
            if ($job instanceof SendDonationReceipt && $job->lineId === $lineId) {
                $found++;
            }
        }

        return $found;
    }
}
