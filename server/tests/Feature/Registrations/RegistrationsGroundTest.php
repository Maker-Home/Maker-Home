<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonMerger;
use App\Contracts\Sessions\RegistrationDetails;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Sessions\RegistrationState;
use App\Models\Registrations\Registration;
use App\Services\Registrations\RegistrationDetailsReader;
use App\Services\Registrations\RegistrationNotices;
use App\Support\Api\Caller;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * What the registrations part gives the rest (docs/design.md EVT-3, EVT-6, EVT-29, MEM-14, PAY-17, P6):
 * its record passes the census and keeps no state and no count of seats; one person holds one live
 * registration for a session, held by the database; the calendar's contract answers what a session is to a
 * person; a session's seat and its materials are priced by the price quote; the notice Registered carries
 * an online session's link; and a merge of two people registered for one session is refused.
 */
final class RegistrationsGroundTest extends RegistrationsTestCase
{
    public function test_the_record_passes_the_census_and_keeps_no_state_and_no_count_of_seats(): void
    {
        $this->assertContains(Registration::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([Registration::class]));
        $this->assertContains('registrations', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['registrations']));
        foreach (['registrations', 'events'] as $table) {
            // How many guests a registration brings is what was asked, not a count worked out of records.
            foreach (array_diff(DB::getSchemaBuilder()->getColumnListing($table), ['guest_count']) as $column) {
                $this->assertDoesNotMatchRegularExpression('/status|state|taken|left|seats_|count/', $column, "{$table}.{$column}");
            }
        }
    }

    public function test_one_person_holds_one_live_registration_for_an_event_by_the_database(): void
    {
        $index = (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', ['registrations_one_live']);

        $this->assertStringContainsString('UNIQUE INDEX', $index);
        $this->assertStringContainsString('(session_id, person_id) WHERE (canceled_at IS NULL)', $index);
    }

    public function test_the_calendar_is_told_what_each_event_is_to_a_person(): void
    {
        $this->assertInstanceOf(RegistrationDetailsReader::class, $this->app->make(RegistrationDetails::class));
        $member = $this->member();
        $registered = $this->membersClass(price: 0);
        $open = $this->membersClass();
        $full = $this->membersClass(seats: 1, price: 0);
        $this->registrations->registered($registered, $member);
        $this->registrations->registered($full, $this->member());

        $details = $this->app->make(RegistrationDetails::class)->listForPerson($member, [$registered, $open, $full], new Caller(CredentialType::Token, $member->publicId(), PublicId::fromStream(random_bytes(...)), [TokenScope::Everything]));

        $this->assertSame(RegistrationState::Confirmed, $details[$registered->id]->registration?->state);
        $this->assertFalse($details[$registered->id]->mayRegister);
        $this->assertTrue($details[$open->id]->mayRegister);
        $this->assertNull($details[$open->id]->registration);
        $this->assertFalse($details[$full->id]->mayRegister);
        $this->assertInstanceOf(Refusal::class, $details[$full->id]->whyNot);
        $this->assertSame('This event is full.', $details[$full->id]->whyNot->message);
    }

    public function test_an_events_seat_is_priced_at_the_members_price_and_its_materials_at_its_fee(): void
    {
        $session = $this->twoPriceClass(member: 3000, nonmember: 4500, materials: 800);
        $things = $this->app->make(QuotableThings::class);
        $ask = new QuoteAsk($session->public_id, null, $this->fixture->day(0));

        $this->assertSame(3000, $things->find(InvoiceLineType::ClassSeat, $ask)?->amount->amount);
        $this->assertSame(800, $things->find(InvoiceLineType::MaterialsFee, $ask)?->amount->amount);
        $this->assertNull($things->find(InvoiceLineType::ClassSeat, new QuoteAsk($this->unknownId()->value, null, $this->fixture->day(0))));
    }

    public function test_the_notice_registered_carries_an_online_events_link(): void
    {
        $member = $this->member();
        $program = $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0));
        $session = $this->sessions->onlineClass($this->category, $program, $this->at(8));
        $registration = $this->registrations->registered($session, $member)->registrations[0];

        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::REGISTERED, $registration->public_id));

        $sent = array_values(array_filter($this->notifier->sent, static fn (array $notice): bool => $notice['key'] === RegistrationNotices::REGISTERED && $notice['origin'] === RegistrationNotices::REGISTERED.'.'.$registration->public_id));
        $this->assertCount(1, $sent);
        $this->assertSame('online, at https://meet.example.org/class-one', $sent[0]['target']->parameters['where']);
        $this->assertSame('you', $sent[0]['target']->parameters['person']);
        $this->assertFalse($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::NOT_PAID, $registration->public_id), 'A registration that stands is not told it was canceled.');
    }

    public function test_two_people_registered_for_one_event_are_not_merged(): void
    {
        $session = $this->membersClass(price: 0);
        $kept = $this->people->person();
        $this->fixture->inGoodStanding(holder: $kept);
        $this->signAgreement($kept);
        $merged = $this->people->person();
        $this->fixture->inGoodStanding(holder: $merged);
        $this->signAgreement($merged);
        $this->registrations->registered($session, $kept);
        $this->registrations->registered($session, $merged);

        $refused = DB::transaction(fn (): object => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('alreadyRegistered', $refused->code->value);
    }
}
