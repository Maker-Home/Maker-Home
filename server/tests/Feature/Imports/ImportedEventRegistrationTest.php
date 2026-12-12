<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\HookName;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Events\Event;
use App\Models\Imports\ImportLink;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRules;
use App\Services\Events\EventSeats;
use App\Services\Imports\EventImport;
use App\Services\Imports\ImportedRegistrations;
use App\Services\Imports\ImportLinks;
use App\Services\Registrations\AttendanceDue;
use App\Services\Registrations\AttendanceDueAnnouncements;
use App\Services\Registrations\AttendanceReader;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Imports\ImportEventsRead;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Registrations\RegistrationCanceled;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * An event an import brought is a live event here (docs/design.md MIG-6, EVT-3, PAY-16): a member
 * registers for it and pays its member's price, copied from the source, as for any event, and the
 * payment confirms the registration. Bringing it charged nobody; the registration is the member's own act.
 * A run that moves it tells each person registered here once, with the notice a move by an admin sends,
 * and announces nothing; an event with no registration here tells nobody, nor does a run that moves
 * nothing.
 *
 * A registration the source holds is brought as a real registration (MIG-6, EVT-6, MIG-23): it tells,
 * charges and grants nothing, is no no-show and shows on its person's page and on the roster; a person
 * registers here beside the brought ones until the seats are gone, and is then refused; more at the source
 * than seats are all brought, the event stands full and nobody's seat is taken; a person registered here and
 * at the source holds the seat here; a run that moves a coming event tells those registered here and not
 * those brought, and one that moves an event that had ended tells nobody; an admin's
 * cancel of one gives nothing back here and frees its seat; only an import brings or cancels one so; and an
 * event that had ended when it was brought is passed over and never due, while one still to come comes due
 * as any.
 */
final class ImportedEventRegistrationTest extends RegistrationsTestCase
{
    /** What the last import of the test listed. */
    private ImportTally $tally;

    public function test_a_member_registers_for_an_imported_event_and_pays_its_members_price_as_for_any_event(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $charges = $this->stored(Charge::class)->count();
        $event = $this->imported(1800);
        $this->assertSame($charges, $this->stored(Charge::class)->count(), 'Bringing it charged nobody.');
        $headers = [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value];

        $response = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/eventRegistrations', ['eventId' => $event->public_id, ...$this->shownTotal($event, $member)], $headers)->assertStatus(201);

        $response->assertJsonPath('registrations.0.state', 'awaitingPayment')->assertJsonPath('registrations.0.priceFor', 'member')
            ->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.amount.amount', 1800);
        $this->work();
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$response->json('registrations.0.id'), headers: $as)->assertStatus(200)->assertJsonPath('state', 'confirmed');
    }

    public function test_a_run_that_moves_an_imported_event_tells_each_person_registered_here_once_and_announces_nothing(): void
    {
        $member = $this->member();
        $externalId = 'ev-'.bin2hex(random_bytes(4));
        $event = $this->imported(1800, $externalId);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $hooks = DB::table('hook_outbox')->count();

        $this->imported(1800, $externalId, 11);

        $this->assertSame([RegistrationNotices::CHANGED], array_values(array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::CHANGED)), 'Told once.');
        $this->assertSame($hooks, DB::table('hook_outbox')->count(), 'Nothing is announced.');
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CHANGED, $registration->public_id, 'sample-move'));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame(rtrim(EventImport::MOVE_REASON, '.'), $sent['target']->parameters['reason']);
        $this->assertSame('The sample hall', $sent['target']->parameters['where']);

        $this->imported(1800, $externalId, 11);

        $this->assertCount(1, array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::CHANGED), 'A run that moves nothing tells nobody.');
    }

    public function test_a_run_that_moves_an_imported_event_with_no_registration_here_tells_nobody(): void
    {
        $externalId = 'ev-'.bin2hex(random_bytes(4));
        $this->imported(1800, $externalId);
        $notices = $this->noticeJobs();

        $this->imported(1800, $externalId, 11);

        $this->assertSame($notices, $this->noticeJobs());
    }

    public function test_a_brought_registration_tells_charges_and_grants_nothing_is_no_no_show_and_shows_on_the_persons_page(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $reference = $this->linked($member);
        $tables = ['hook_outbox', 'jobs', 'messages', 'invoices', 'invoice_lines', 'payments', 'payment_allocations', 'charges', 'credits', 'refund_orders', 'event_check_ins', 'event_no_shows', 'event_registration_certifications', 'certification_holdings', 'class_passes', 'access_records'];
        $before = $this->counts($tables);

        $event = $this->imported(1800, null, 10, self::registration(0, $reference, 1));

        $registration = $this->brought($reference);
        $this->assertSame($before, $this->counts($tables), 'No hook, no notice, no message, no ledger row, no charge, no check-in, no no-show, no certification, no class pass and no access row.');
        $this->assertSame([], $this->noticesFor($registration->public_id));
        $this->assertSame([true, Registrations::BROUGHT_REASON, 0, null, null], [$registration->without_charge, $registration->reason, $registration->price_amount, $registration->invoice_id, $registration->completed_at]);
        $this->assertNull($this->app->make(AttendanceReader::class)->of([$registration])[$registration->id]->attendance, 'No no-show.');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'confirmed')->assertJsonPath('guestCount', 1);
        $this->assertSame([$registration->id], array_map(static fn (Registration $one): int => $one->id, $this->app->make(Registrations::class)->liveOf($event)), 'On the roster.');
    }

    public function test_a_person_registers_here_beside_the_brought_ones_until_the_seats_are_gone_and_is_then_refused(): void
    {
        $first = $this->linked($this->people->person());
        $second = $this->linked($this->people->person());
        $event = $this->imported(1800, null, 10, [...self::registration(0, $first, 2), ...self::registration(1, $second)]);
        $this->assertSame(1, $this->seatsLeft($event), 'Four of five seats are taken: a person and two guests, and one more.');
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/eventRegistrations', ['eventId' => $event->public_id, ...$this->shownTotal($event, $member)], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
        $late = $this->member();
        [, $lateAs] = $this->signedIn(person: $late);

        $refused = $this->callOperation('POST', '/api/v1/people/'.$late->public_id.'/eventRegistrations', ['eventId' => $event->public_id, ...$this->shownTotal($event, $late)], [...$lateAs, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'eventFull');
        $this->assertSame(0, $this->seatsLeft($event));
    }

    public function test_more_registrations_at_the_source_than_seats_are_all_brought_the_event_stands_full_and_nobodys_seat_is_taken(): void
    {
        $member = $this->member();
        $externalId = 'ev-'.bin2hex(random_bytes(4));
        $event = $this->imported(1800, $externalId);
        $here = $this->registrations->registered($event, $member)->registrations[0];
        $more = [];
        for ($index = 0; $index < 6; $index++) {
            $more = [...$more, ...self::registration($index, $this->linked($this->people->person()))];
        }

        $this->imported(1800, $externalId, 10, $more);

        $this->assertSame(7, $this->stored(Registration::class)->where('event_id', $event->id)->whereNull('canceled_at')->count(), 'Every one is brought.');
        $this->assertNull($this->stored(Registration::class)->whereKey($here->id)->sole()->canceled_at, 'The seat here stands.');
        $this->assertSame(0, $this->seatsLeft($event), 'Full, and never below none.');
        $this->assertContains(['events', $externalId, 'Its registrations take 7 seats of its 5, 2 more than it has. Every registration at the source is brought, so it stands full here.'], $this->runLines());
    }

    public function test_a_person_who_registered_here_and_at_the_source_holds_one_seat_the_one_here(): void
    {
        $member = $this->member();
        $externalId = 'ev-'.bin2hex(random_bytes(4));
        $event = $this->imported(1800, $externalId);
        $here = $this->registrations->registered($event, $member)->registrations[0];
        $reference = $this->linked($member);

        $this->imported(1800, $externalId, 10, self::registration(0, $reference));

        $this->assertSame([$here->id], array_map(static fn (Registration $one): int => $one->id, $this->app->make(Registrations::class)->liveOf($event)));
        $this->assertSame(0, $this->stored(ImportLink::class)->where('type', ImportLinkType::Registration->value)->where('source_reference', 're-'.$reference)->count(), 'The source\'s is linked to nothing.');
        $this->assertContains([ImportedRegistrations::LINE_TYPE, 're-'.$reference, ImportedRegistrations::REGISTERED_HERE_TOO." It is a registration for the event {$externalId}."], $this->runLines());
    }

    public function test_a_run_that_moves_a_coming_event_tells_the_person_registered_here_and_not_the_one_brought(): void
    {
        $reference = $this->linked($this->people->person());
        $externalId = 'ev-'.bin2hex(random_bytes(4));
        $fields = self::registration(0, $reference);
        $event = $this->imported(1800, $externalId, 10, $fields);
        $here = $this->registrations->registered($event, $this->member())->registrations[0];
        $this->work();
        $brought = $this->brought($reference);
        $notices = $this->noticeJobs();

        $this->imported(1800, $externalId, 11, $fields);

        $this->assertSame([RegistrationNotices::CHANGED], array_values(array_filter($this->noticesFor($here->public_id), static fn (string $key): bool => $key === RegistrationNotices::CHANGED)), 'The one registered here is told once.');
        $this->assertSame([], $this->noticesFor($brought->public_id), 'The source tells its own.');
        $this->assertSame($notices + 1, $this->noticeJobs(), 'One notice.');
    }

    public function test_a_run_that_moves_an_event_that_had_ended_tells_nobody(): void
    {
        $externalId = 'ev-'.bin2hex(random_bytes(4));
        $event = $this->imported(1800, $externalId, 1);
        $here = $this->registrations->registered($event, $this->member())->registrations[0];
        $this->work();
        $this->travel(3)->days();
        $notices = $this->noticeJobs();

        $this->imported(1800, $externalId, 5);

        $this->assertContains(['events', $externalId, 'It differs here, and is not changed: This event is over.'], $this->runLines(), 'An event that had ended keeps its times.');
        $this->assertSame([], array_values(array_filter($this->noticesFor($here->public_id), static fn (string $key): bool => $key === RegistrationNotices::CHANGED)));
        $this->assertSame($notices, $this->noticeJobs());
    }

    public function test_an_admins_cancel_of_a_brought_registration_gives_nothing_back_here_and_frees_its_seat(): void
    {
        $reference = $this->linked($this->people->person());
        $event = $this->imported(1800, null, 10, self::registration(0, $reference));
        $this->assertSame(4, $this->seatsLeft($event));
        $tables = ['refund_orders', 'credits', 'invoice_adjustments', 'charges'];
        $before = $this->counts($tables);

        $canceled = $this->app->make(Registrations::class)->cancel($this->brought($reference), ActedBy::person($this->people->person()), true, 'Asked to cancel at the desk.');

        $this->assertInstanceOf(RegistrationCanceled::class, $canceled);
        $this->assertNull($canceled->refund, 'Nothing is given back here: the money is in the old member system.');
        $this->assertSame($before, $this->counts($tables));
        $this->assertSame(5, $this->seatsLeft($event));
    }

    public function test_only_an_import_brings_or_cancels_a_registration_as_its_source_holds_it(): void
    {
        $reference = $this->linked($this->people->person());
        $event = $this->imported(1800, null, 10, self::registration(0, $reference));
        $registrations = $this->app->make(Registrations::class);
        try {
            $registrations->bring($event, $this->people->person(), 0);
            $this->fail('A person acting brings nothing.');
        } catch (\LogicException $thrown) {
            $this->assertStringContainsString('Only an import run', $thrown->getMessage());
        }
        try {
            $registrations->cancelBrought($this->brought($reference));
            $this->fail('A person acting cancels nothing as the source holds it.');
        } catch (\LogicException $thrown) {
            $this->assertStringContainsString('Only an import run', $thrown->getMessage());
        }
        $this->assertNull($this->brought($reference)->canceled_at);
    }

    public function test_an_event_that_had_ended_when_it_was_brought_is_passed_over_and_never_comes_due(): void
    {
        $reference = $this->linked($this->people->person());
        $event = $this->imported(1800, null, -10, self::registration(0, $reference));
        $this->assertNotNull($this->brought($reference)->confirmed_at);
        $this->assertTrue(DB::table('attendance_due_announcements')->where('event_id', $event->id)->where('passed_over', true)->exists());

        $this->travel(30)->days();

        $this->assertFalse($this->app->make(AttendanceDue::class)->events()->whereKey($event->id)->exists(), 'Never due.');
        $this->app->make(AttendanceDueAnnouncements::class)->announce();
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::EventAttendanceDue->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->count(), 'Never told of.');
    }

    public function test_an_event_still_to_come_when_it_was_brought_comes_due_as_any(): void
    {
        $this->settings->set(RegistrationSettings::ATTENDANCE_DUE_DAYS, 2);
        $reference = $this->linked($this->people->person());
        $event = $this->imported(1800, null, 2, self::registration(0, $reference));
        $this->assertFalse(DB::table('attendance_due_announcements')->where('event_id', $event->id)->exists());

        $this->travel(5)->days();

        $this->assertTrue($this->app->make(AttendanceDue::class)->events()->whereKey($event->id)->exists());
    }

    /**
     * How many notices of a registration wait to be sent.
     */
    private function noticeJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%SendRegistrationNotice%')->count();
    }

    /**
     * An event brought, or changed where it is linked already, by an import run from a source's record:
     * published, with a member's price and a nonmember's.
     *
     * @param  int  $memberPrice  The member's price, in minor units.
     * @param  ?string  $externalId  The source's id for it; a new one when null.
     * @param  int  $days  How many days on it starts; negative goes back.
     * @param  array<string, string|int|bool>  $more  Fields that replace or add to these, its registrations among them.
     */
    private function imported(int $memberPrice, ?string $externalId = null, int $days = 10, array $more = []): Event
    {
        $start = CarbonImmutable::instance($this->at($days));
        $record = new ImportedRecord(ImportType::Events, $externalId ?? 'ev-'.bin2hex(random_bytes(4)), [
            ImportFields::TITLE => 'Sample Imported Event',
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => $memberPrice,
            ImportFields::NONMEMBER_PRICE => $memberPrice + 1000,
            ImportFields::SEAT_LIMIT => 5,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::meetingField(0, ImportFields::STARTS_AT) => $start->format(\DateTimeInterface::ATOM),
            ImportFields::meetingField(0, ImportFields::ENDS_AT) => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => $this->category->name,
            ...$more,
        ]);
        $tally = new ImportTally;
        // The event's tag marks a general event, so it is never a class.
        $this->settings->set(ImportSettings::GENERAL_EVENT_TAGS, [$this->plugin->name() => [$this->category->name]]);
        $this->asImport(function () use ($record, $tally): void {
            $this->app->make(EventImport::class)->placeAll($this->pluginId(), $this->plugin->name(), new ImportEventsRead([$record], [$record->externalId => $record], [], false, CarbonImmutable::now()), $tally);
        });
        $this->tally = $tally;
        $link = $this->stored(ImportLink::class)->where('plugin_id', $this->pluginId())->where('type', ImportLinkType::Event->value)->where('source_reference', $record->externalId)->sole();

        return $this->stored(Event::class)->whereKey($link->event_id)->sole();
    }

    /**
     * Do something as an import run does it.
     *
     * @param  \Closure(): void  $work  What is done.
     */
    private function asImport(\Closure $work): void
    {
        $import = new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'importRun:sample');
        $this->app->make(ActorContext::class)->actingAs($import, static function () use ($work): bool {
            $work();

            return true;
        });
    }

    /**
     * The plugin record the events are brought from.
     */
    private function pluginId(): int
    {
        return $this->plugin->recordId ?? throw new \LogicException('The plugin is on record.');
    }

    /**
     * A person's link from the source, under a new id of the source's.
     *
     * @param  Person  $person  The person.
     * @return string The source's id for them.
     */
    private function linked(Person $person): string
    {
        $reference = 'pe-'.bin2hex(random_bytes(4));
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($this->pluginId(), ImportLinkType::Person, $reference, $person->id));

        return $reference;
    }

    /**
     * The fields of one registration of an event, not canceled.
     *
     * @param  int  $index  Its place in the event's list, from 0.
     * @param  string  $personRef  The source's id for its person.
     * @param  int  $guests  Its guests.
     * @return array<string, string|int|bool>
     */
    private static function registration(int $index, string $personRef, int $guests = 0): array
    {
        return [
            ImportFields::registrationField($index, ImportFields::REGISTRATION_ID) => 're-'.$personRef,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_PERSON) => $personRef,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_GUESTS) => $guests,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_CANCELED) => false,
        ];
    }

    /**
     * The registration a source's registration of a person was brought as.
     *
     * @param  string  $personRef  The source's id for its person.
     */
    private function brought(string $personRef): Registration
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $this->pluginId())->where('type', ImportLinkType::Registration->value)->where('source_reference', 're-'.$personRef)->sole();

        return $this->stored(Registration::class)->whereKey($link->event_registration_id)->sole();
    }

    /**
     * What the last import of the test listed, as type, reference and reason.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function runLines(): array
    {
        return array_map(static fn (array $line): array => [$line['type'], $line['reference'], $line['reason']], $this->tally->unplacedRecords());
    }

    /**
     * The seats left of an event, never below none.
     *
     * @param  Event  $event  The event.
     */
    private function seatsLeft(Event $event): ?int
    {
        $rules = $this->app->make(EventRules::class)->of([$event]);

        return $this->app->make(EventSeats::class)->of([$event], $rules)[$event->id]->left;
    }

    /**
     * How many rows each of some tables holds.
     *
     * @param  list<string>  $tables  The tables.
     * @return array<string, int>
     */
    private function counts(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
