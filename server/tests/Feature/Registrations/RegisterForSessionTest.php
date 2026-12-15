<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Registrations\Registration;
use App\Services\Ledger\LedgerReader;
use App\Services\Registrations\RegistrationNotices;
use App\Support\Refusal;
use App\Support\Sessions\SeatsTaken;
use Illuminate\Support\Facades\DB;

/**
 * Registering for a session (docs/design.md EVT-3, EVT-6, PAY-16; proposals N2 and N4 of the plan):
 * registerForSession takes the seat at once and orders the charge of the member's price to the member's own
 * saved method; a repeat with the same key registers nothing more; the payment confirms it; a charge that
 * fails cancels it, frees the seat and voids its lines, and the member is told; a charge not yet settled
 * keeps the seat; a session with nothing to pay confirms at once; a refusal part way leaves nothing; and the
 * operation answers what it declares.
 */
final class RegisterForSessionTest extends RegistrationsTestCase
{
    public function test_a_member_registers_the_seat_is_taken_and_the_charge_is_ordered_once_then_the_payment_confirms_it(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $session = $this->membersClass(seats: 3, price: 2500);
        $headers = [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value];
        $path = '/api/v1/people/'.$member->public_id.'/registrations';

        $response = $this->callOperationFromRead('POST', $path, ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');

        $response->assertJsonPath('registrations.0.person.id', $member->public_id)->assertJsonPath('registrations.0.state', 'awaitingPayment')
            ->assertJsonPath('registrations.0.priceFor', 'member')->assertJsonPath('registrations.0.price.amount', 2500)
            ->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.payer.id', $member->public_id)->assertJsonPath('charge.amount.amount', 2500);
        $this->callOperationFromRead('POST', $path, ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], $headers)->assertStatus(201)->assertJsonPath('registrations.0.id', $response->json('registrations.0.id'));
        $this->assertSame(1, $this->stored(Registration::class)->where('person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]), 'The seat is taken from the moment the registration is made.');

        $this->work();

        $registrationId = (string) $response->json('registrations.0.id');
        $this->callOperation('GET', '/api/v1/registrations/'.$registrationId, headers: $as)->assertStatus(200)
            ->assertJsonPath('state', 'confirmed')->assertHeader('Cache-Control', 'no-store');
        $this->assertSame(1, $this->hooksOf('registration.confirmed', $registrationId));
        $this->assertSame([RegistrationNotices::REGISTERED], $this->noticesFor($registrationId));
    }

    public function test_a_members_personal_token_registers_them_for_a_priced_class_with_one_charge_made_under_the_token(): void
    {
        $member = $this->member();
        [, $token, $tokenId] = $this->signedInWithPersonalToken(person: $member);
        $session = $this->membersClass(seats: 3, price: 2500);
        $headers = [...$token, 'Idempotency-Key' => 'register-'.$this->unknownId()->value];
        $path = '/api/v1/people/'.$member->public_id.'/registrations';

        $response = $this->callOperationFromRead('POST', $path, ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], $headers)->assertStatus(201)
            ->assertJsonPath('registrations.0.state', 'awaitingPayment')->assertJsonPath('charge.amount.amount', 2500);
        $this->callOperationFromRead('POST', $path, ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], $headers)->assertStatus(201)->assertJsonPath('charge.id', $response->json('charge.id'));

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame([$tokenId], $this->madeInSessions((string) $response->json('charge.id')));
        $this->assertSame([$tokenId], $this->madeInSessions((string) $response->json('registrations.0.id')));
    }

    public function test_a_charge_that_fails_cancels_the_registration_frees_the_seat_voids_the_lines_and_tells_the_member(): void
    {
        $member = $this->member('neverWorks');
        $session = $this->membersClass(seats: 1);

        $made = $this->registrations->registered($session, $member);
        $this->assertInstanceOf(Charge::class, $made->charge);
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]));

        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->whereKey($made->charge->id)->sole()->state);
        $registration = $this->stored(Registration::class)->whereKey($made->registrations[0]->id)->sole();
        $this->assertNotNull($registration->canceled_at);
        $this->assertSame([$session->id => 0], $this->app->make(SeatsTaken::class)->of([$session->id]), 'A registration canceled frees its seat at once.');
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->where('type', 'void')->count());
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'Nothing is owed for a seat never held.');
        $this->assertSame(1, $this->hooksOf('registration.canceled', $registration->public_id));
        $this->assertSame(0, $this->hooksOf('registration.confirmed', $registration->public_id));
        $this->assertSame([RegistrationNotices::NOT_PAID], $this->noticesFor($registration->public_id));
        $this->assertSame(0, DB::table('hook_outbox')->where('name', 'recoveryCase.opened')->whereRaw("ids->>'personId' = ?", [$member->public_id])->count());
        $this->registrations->registered($session, $this->member());
    }

    public function test_a_charge_not_yet_settled_fails_nothing_and_its_seat_stays_taken(): void
    {
        $member = $this->member('pending');
        $session = $this->membersClass(seats: 1);

        $made = $this->registrations->registered($session, $member);
        $this->work();

        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($made->charge?->id)->sole()->state);
        $registration = $this->stored(Registration::class)->whereKey($made->registrations[0]->id)->sole();
        $this->assertNull($registration->canceled_at);
        $this->assertNull($registration->confirmed_at);
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]));
        $this->assertSame('sessionFull', $this->refusalCode($this->registrations->attempt($session, $this->member())));
    }

    public function test_an_event_with_nothing_to_pay_confirms_at_once_and_raises_no_invoice(): void
    {
        $member = $this->member(null);
        $session = $this->membersClass(price: 0);

        $made = $this->registrations->registered($session, $member);

        $this->assertNull($made->charge);
        $this->assertNotNull($made->registrations[0]->confirmed_at);
        $this->assertNull($made->registrations[0]->invoice_id);
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertSame(1, $this->hooksOf('registration.confirmed', $made->registrations[0]->public_id));
    }

    public function test_a_registration_refused_part_way_writes_nothing_and_the_seat_stays_free(): void
    {
        $member = $this->member(null);
        [, $as] = $this->signedIn(person: $member);
        $session = $this->membersClass(seats: 1);
        $registrations = $this->stored(Registration::class)->count();
        $hooks = DB::table('hook_outbox')->count();
        $jobs = DB::table('jobs')->count();

        $this->callOperationFromRead('POST', '/api/v1/people/'.$member->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');

        $this->assertSame($registrations, $this->stored(Registration::class)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertSame($hooks, DB::table('hook_outbox')->count());
        $this->assertSame($jobs, DB::table('jobs')->count());
        $this->assertSame([$session->id => 0], $this->app->make(SeatsTaken::class)->of([$session->id]));
    }

    public function test_the_materials_fee_is_its_own_line_and_both_are_paid_before_it_is_confirmed(): void
    {
        $member = $this->member();
        $session = $this->twoPriceClass(member: 3000, nonmember: 4500, materials: 800);

        $made = $this->registrations->registered($session, $member);

        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $made->registrations[0]->invoice_id)->orderBy('position')->get();
        $this->assertSame(['classSeat', 'materialsFee'], $lines->map(static fn (InvoiceLine $line): string => $line->type->value)->all());
        $this->assertSame([3000, 800], $lines->map(static fn (InvoiceLine $line): int => $line->amount)->all());
        $words = $lines->map(static fn (InvoiceLine $line): string => $line->words)->all();
        $this->assertStringStartsWith('Seat at ', $words[0]);
        $this->assertSame('Materials for '.substr($words[0], strlen('Seat at ')), $words[1]);
        foreach ($words as $said) {
            $this->assertStringNotContainsString($member->display_name, $said, 'A line names no person, as a purchase\'s lines do, so a receipt reads the same however it is paid.');
            $this->assertStringNotContainsString(', for ', $said);
        }
        $this->assertSame(3800, $made->charge?->amount);
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($made->registrations[0]->id)->sole()->confirmed_at);
    }

    public function test_another_persons_id_is_refused_as_an_id_of_nobody_an_undeclared_field_is_refused_and_a_key_is_required(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $other = $this->member();
        $session = $this->membersClass();
        $key = fn (): array => ['Idempotency-Key' => 'register-'.$this->unknownId()->value];

        $theirs = $this->callOperationFromRead('POST', '/api/v1/people/'.$other->public_id.'/registrations', ['sessionId' => $session->public_id], [...$as, ...$key()])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $nobody = $this->callOperationFromRead('POST', '/api/v1/people/'.$this->unknownId()->value.'/registrations', ['sessionId' => $session->public_id], [...$as, ...$key()])->assertStatus(403);
        $this->assertSame($nobody->json('error'), $theirs->json('error'));
        $this->callOperationFromRead('POST', '/api/v1/people/'.$member->public_id.'/registrations', ['sessionId' => $session->public_id, 'seats' => 2], [...$as, ...$key()])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('POST', '/api/v1/people/'.$member->public_id.'/registrations', ['sessionId' => $this->unknownId()->value], [...$as, ...$key()])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields.sessionId', 'Nothing with this id could be found.');
        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', '/api/v1/people/'.$member->public_id.'/registrations', ['sessionId' => $session->public_id], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->assertSame(0, $this->stored(Registration::class)->whereIn('person_id', [$member->id, $other->id])->count());
    }

    public function test_a_person_reads_and_lists_their_own_and_another_persons_are_refused(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $other = $this->member();
        $mine = $this->registrations->registered($this->membersClass(), $member)->registrations[0];
        $theirs = $this->registrations->registered($this->membersClass(), $other)->registrations[0];

        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/registrations', headers: $as)->assertStatus(200)
            ->assertHeader('Cache-Control', 'no-store')->assertJsonPath('items.0.id', $mine->public_id)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/registrations', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $unknown = $this->callOperation('GET', '/api/v1/registrations/'.$this->unknownId()->value, headers: $as)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/registrations/'.$theirs->public_id, headers: $as)->assertStatus(403)->assertJsonPath('error', $unknown->json('error'));
    }

    public function test_a_personal_token_reads_its_persons_registrations_and_cancels_one_as_its_person_may(): void
    {
        $member = $this->member();
        [, $personal] = $this->signedInWithPersonalToken(person: $member);
        $registration = $this->registrations->registered($this->membersClass(price: 0), $member)->registrations[0];

        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/registrations', headers: $personal)->assertStatus(200)->assertJsonPath('items.0.id', $registration->public_id);
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $personal)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], [...$personal, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])->assertSuccessful();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->value('canceled_at'));
    }

    /**
     * The code of a refusal, or `registered` for an answer that is not one.
     *
     * @param  object  $result  What registering answered.
     */
    private function refusalCode(object $result): string
    {
        return $result instanceof Refusal ? $result->code->value : 'registered';
    }
}
