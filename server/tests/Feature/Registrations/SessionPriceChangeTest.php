<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\ProgramAudience;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;

/**
 * A changed price of the program of a published session, as the people who paid for it meet it (docs/design.md
 * EVT-1, EVT-8): what anyone has paid never changes, nothing more is owed, nothing is given back and nobody is
 * told; and so for a changed price and fewer seats on the program of a run, which frees and takes no seat.
 */
final class SessionPriceChangeTest extends RegistrationsTestCase
{
    public function test_a_changed_price_changes_no_registration_no_line_of_the_ledger_and_tells_nobody(): void
    {
        $session = $this->sessions->event('Priced meetup', [$this->category], SessionFixture::areaById($this->ground->area('Meetup room')->id), $this->at(10), [
            'audience' => ProgramAudience::Everyone,
            'seats' => 10,
            'prices.member' => $this->money(2000),
            'prices.nonmember' => $this->money(3500),
        ]);
        $member = $this->member();
        $nonmember = $this->people->withSignIn();
        $this->savedFake($nonmember, $this->plugin);
        $this->signAgreement($nonmember);
        $registrations = [$this->paid($session, $member), $this->paid($session, $nonmember)];
        $people = [$member->id, $nonmember->id];
        $before = $this->ledgerOf($people);
        $notices = array_map(fn (Registration $registration): array => $this->noticesFor($registration->public_id), $registrations);
        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        [, $programs] = $this->signedIn([Permission::EventsProgramEdit, Permission::EventsProgramView]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$this->programOf($session)->public_id, ['pricingLevels' => [['memberPrice' => ['amount' => 4000, 'currency' => $this->money(0)->currency], 'nonmemberPrice' => ['amount' => 500, 'currency' => $this->money(0)->currency]]]], $programs)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice.amount', 4000)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 500);
        $this->assertSame(0, $this->changesOf($session), 'A change of the program\'s price is no change of the session: nothing is announced, so no listener tells anyone.');
        $this->travel(5)->minutes();
        $this->work();

        $this->assertSame($before, $this->ledgerOf($people), 'No registration, invoice, line, payment, refund or charge changes.');
        $this->assertSame($notices, array_map(fn (Registration $registration): array => $this->noticesFor($registration->public_id), $registrations), 'Nobody is told.');
        $this->assertSame([2000, 3500], array_map(fn (Registration $registration): int => (int) DB::table('invoice_lines')->where('invoice_id', $this->stored(Registration::class)->whereKey($registration->id)->sole()->invoice_id)->sum('amount'), $registrations), 'Each paid the price it registered at.');
    }

    public function test_a_changed_price_and_fewer_seats_on_the_program_of_a_run_change_no_registration_no_line_of_the_ledger_and_tell_nobody(): void
    {
        $first = $this->sessions->event('Priced run', [$this->category], SessionFixture::areaById($this->ground->area('Run room')->id), $this->at(10), [
            'audience' => ProgramAudience::Everyone,
            'seats' => 10,
            'prices.member' => $this->money(2000),
            'prices.nonmember' => $this->money(3500),
        ]);
        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $this->callOperation('POST', '/api/v1/sessions/'.$first->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);
        $run = [$first, $this->stored(Session::class)->where('first_of_run_session_id', $first->id)->sole()];
        $member = $this->member();
        $nonmember = $this->people->withSignIn();
        $this->savedFake($nonmember, $this->plugin);
        $this->signAgreement($nonmember);
        $registrations = [$this->paid($run[0], $member), $this->paid($run[1], $member), $this->paid($run[1], $nonmember)];
        $people = [$member->id, $nonmember->id];
        $before = $this->ledgerOf($people);
        $notices = array_map(fn (Registration $registration): array => $this->noticesFor($registration->public_id), $registrations);
        $currency = $this->money(0)->currency;

        [, $programs] = $this->signedIn([Permission::EventsProgramEdit, Permission::EventsProgramView]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$this->programOf($run[0])->public_id, ['pricingLevels' => [['memberPrice' => ['amount' => 4000, 'currency' => $currency], 'nonmemberPrice' => ['amount' => 500, 'currency' => $currency]]], 'seats' => 1], $programs)
            ->assertStatus(200);
        foreach ($run as $session) {
            $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice.amount', 4000)->assertJsonPath('seats.limit', 1);
            $this->assertSame(0, $this->changesOf($session), 'Nothing is announced of a session of the run.');
        }
        $this->travel(5)->minutes();
        $this->work();

        $this->assertSame($before, $this->ledgerOf($people), 'No registration, invoice, line, payment, refund or charge changes, and no seat is freed or taken.');
        $this->assertSame($notices, array_map(fn (Registration $registration): array => $this->noticesFor($registration->public_id), $registrations), 'Nobody is told.');
        $this->assertSame([1, 2], array_map(fn (Session $session): int => $this->stored(Registration::class)->where('session_id', $session->id)->whereNull('canceled_at')->count(), $run), 'Each keeps its seat.');
    }

    /**
     * A registration its person paid for with their saved method.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person.
     */
    private function paid(Session $session, Person $person): Registration
    {
        $registration = $this->registrations->registered($session, $person)->registrations[0];
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        return $registration;
    }

    /**
     * Every row of the people's registrations and of their part of the ledger and the payments, whole.
     *
     * @param  list<int>  $people  The people's row keys.
     * @return array<string, list<array<string, mixed>>> By table.
     */
    private function ledgerOf(array $people): array
    {
        $rows = static fn (string $table, string $column, array $keys): array => array_values(array_map(get_object_vars(...), DB::table($table)->whereIn($column, $keys)->orderBy('id')->get()->all()));
        $invoices = DB::table('invoices')->whereIn('payer_person_id', $people)->pluck('id')->all();
        $lines = DB::table('invoice_lines')->whereIn('invoice_id', $invoices)->pluck('id')->all();
        $payments = DB::table('payments')->whereIn('payer_person_id', $people)->pluck('id')->all();

        return [
            'registrations' => $rows('registrations', 'person_id', $people),
            'invoices' => $rows('invoices', 'payer_person_id', $people),
            'invoice_lines' => $rows('invoice_lines', 'invoice_id', $invoices),
            'invoice_line_price_changes' => $rows('invoice_line_price_changes', 'invoice_line_id', $lines),
            'invoice_adjustments' => $rows('invoice_adjustments', 'invoice_line_id', $lines),
            'payments' => $rows('payments', 'payer_person_id', $people),
            'payment_allocations' => $rows('payment_allocations', 'invoice_line_id', $lines),
            'credits' => $rows('credits', 'payer_person_id', $people),
            'refunds' => $rows('refunds', 'payment_id', $payments),
            'refund_orders' => $rows('refund_orders', 'person_id', $people),
            'charges' => $rows('charges', 'person_id', $people),
        ];
    }

    /**
     * How many `session.changed` hooks a session has in the outbox.
     *
     * @param  Session  $session  The session.
     */
    private function changesOf(Session $session): int
    {
        return DB::table('hook_outbox')->where('name', HookName::SessionChanged->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count();
    }
}
