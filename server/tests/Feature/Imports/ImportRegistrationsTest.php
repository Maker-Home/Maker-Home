<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Sessions\SessionPriceFor;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Imports\ImportedRegistrations;
use App\Services\Imports\ImportLinks;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use App\Support\ActedBy;
use App\Support\Imports\ImportFields;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Registrations\RegistrationCanceled;
use App\Support\Sessions\SeatsTaken;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The registrations a source holds for its sessions, each brought as a real registration here, canceled and left
 * as the source and this system say (MIG-2, MIG-3, MIG-6, EVT-6).
 */
final class ImportRegistrationsTest extends ImportsTestCase
{
    public function test_each_registration_of_an_event_is_brought_at_no_charge_confirmed_and_linked(): void
    {
        $source = $this->sessionSource();
        [$first, $firstRef] = $this->linkedPerson($source);
        [$second, $secondRef] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [
            ...self::registration(0, 're-1', $firstRef, 2),
            ...self::registration(1, 're-2', $secondRef),
        ]));

        $run = $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $one = $this->broughtRegistration($source, 're-1');
        $this->assertSame([$session->id, $first->id, $first->id, 0, null, true, Registrations::BROUGHT_REASON, 2, null, null], [
            $one->session_id, $one->person_id, $one->registered_by_person_id, $one->price_amount, $one->invoice_id, $one->without_charge, $one->reason, $one->guest_count, $one->canceled_at, $one->completed_at,
        ]);
        $this->assertNotNull($one->confirmed_at, 'Confirmed at once.');
        $this->assertSame($second->id, $this->broughtRegistration($source, 're-2')->person_id);
        $this->assertSame(4, $run->madeCount, 'The session, the program of type event made for its title, and its two registrations.');
        $this->assertContains([ImportedRegistrations::COMPARED, 2, 2], $this->comparison($run), 'The source gives no count, so its registrations not canceled are counted.');
    }

    public function test_a_registration_whose_person_is_not_placed_is_listed_and_a_later_run_brings_it_once_they_are(): void
    {
        $source = $this->sessionSource();
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), self::registration(0, 're-1', 'pe-later')));

        $first = $this->importFrom($source);

        $this->assertSame([[ImportedRegistrations::LINE_TYPE, 're-1', 'The person of this registration is not placed. It is a registration for the event ev-1.']], self::lines(array_values(array_filter($this->notPlacedOf($first), static fn (UnplacedEntry $entry): bool => $entry->type === ImportedRegistrations::LINE_TYPE))));
        $this->assertNull($this->registrationLink($source, 're-1'));
        $person = $this->people->person();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($this->pluginId($source), ImportLinkType::Person, 'pe-later', $person->id));

        $this->importFrom($source);

        $this->assertSame($person->id, $this->broughtRegistration($source, 're-1')->person_id);
    }

    public function test_a_registration_canceled_at_the_source_is_canceled_here_by_the_system_and_frees_its_seat(): void
    {
        $source = $this->sessionSource();
        [, $reference] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference, canceled: true)));

        $run = $this->importFrom($source);

        $registration = $this->broughtRegistration($source, 're-1');
        $this->assertNotNull($registration->canceled_at);
        $this->assertSame([Registrations::BROUGHT_CANCEL_REASON, null, null], [$registration->cancel_reason, $registration->canceled_by_person_id, $registration->refund_order_id]);
        $this->assertSame(1, $run->changedCount);
        $this->assertSame(0, $this->seatsTaken($this->broughtSession($source, 'ev-1')));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference)));
        $again = $this->importFrom($source);
        $this->assertContains([ImportedRegistrations::LINE_TYPE, 're-1', ImportedRegistrations::CANCELED_AT_SOURCE, $registration->person_id], $this->differencesOf($again), 'Given live again, it stays canceled, with the true cause, and every later run lists it so.');
    }

    public function test_a_registration_canceled_here_is_left_and_counted_refused(): void
    {
        $source = $this->sessionSource();
        [$person, $reference] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), self::registration(0, 're-1', $reference)));
        $this->importFrom($source);
        $admin = $this->people->person();
        $canceled = $this->app->make(Registrations::class)->cancel($this->broughtRegistration($source, 're-1'), ActedBy::person($admin), true, 'Asked to cancel at the desk.');
        $this->assertInstanceOf(RegistrationCanceled::class, $canceled);

        $run = $this->importFrom($source);

        $registration = $this->broughtRegistration($source, 're-1');
        $this->assertSame(['Asked to cancel at the desk.', $admin->id], [$registration->cancel_reason, $registration->canceled_by_person_id]);
        $this->assertSame(1, $run->refusedCount);
        $this->assertContains([ImportedRegistrations::LINE_TYPE, 're-1', ImportedRegistrations::CANCELED_HERE, $registration->person_id], $this->differencesOf($run));
        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $registration->session_id)->count(), 'Nothing is brought in its place.');
        $line = $this->entryOf($run, ImportedRegistrations::LINE_TYPE, 're-1');
        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame([PluginReferenceType::Session, $session->public_id, $this->app->make(SessionRules::class)->of([$session])[$session->id]->title, $person->public_id, 'Nothing to do'], [$line->recordType, $line->record?->id->value, $line->name, $line->person?->id->value, $line->step], 'Its line names the session and its person.');
        $this->assertSame($session->starts_at->getTimestamp(), $line->at?->getTimestamp());
    }

    public function test_an_event_changed_here_is_left_and_its_registrations_are_still_brought(): void
    {
        $source = $this->sessionSource();
        [$person, $reference] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start));
        $this->importFrom($source);
        $host = $this->people->person();
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($this->broughtSession($source, 'ev-1'), [$host]));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference)));

        $run = $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame([$host->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(SessionInstructors::class)->of([$session])[$session->id] ?? []), 'Its host named here stands.');
        $this->assertSame($person->id, $this->broughtRegistration($source, 're-1')->person_id, 'Its registration is brought.');
        $this->assertSame([1, 1], [$run->madeCount, $run->refusedCount], 'The registration made; the event changed here, refused.');
    }

    public function test_an_event_whose_change_is_refused_is_undone_alone_and_its_registrations_are_brought(): void
    {
        $source = $this->sessionSource();
        [$person, $reference] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start));
        $this->importFrom($source);
        $before = $this->broughtSession($source, 'ev-1')->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start->addDay(), [ImportFields::TITLE => 'Renamed at the source', ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ...self::registration(0, 're-1', $reference)]));

        $run = $this->importFrom($source);

        $this->assertSame($before, $this->broughtSession($source, 'ev-1')->getAttributes(), 'Nothing of the event is written.');
        $this->assertSame($person->id, $this->broughtRegistration($source, 're-1')->person_id, 'Its registration is brought.');
        $this->assertSame([1, 1, 0], [$run->madeCount, $run->unchangedCount, $run->changedCount], 'The registration made; the event unchanged.');
        $this->assertCount(1, array_filter($this->differencesOf($run), static fn (array $line): bool => $line[1] === 'ev-1' && str_starts_with($line[2], 'This event differs here, and is not changed: ')), 'The event\'s refusal is listed.');
    }

    public function test_an_event_canceled_here_has_nothing_brought_and_its_brought_registrations_are_left(): void
    {
        $source = $this->sessionSource();
        [, $first] = $this->linkedPerson($source);
        [, $second] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $first)));
        $this->importFrom($source);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($this->broughtSession($source, 'ev-1'), 'Canceled here.'));
        $kept = $this->broughtRegistration($source, 're-1')->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [...self::registration(0, 're-1', $first, 2), ...self::registration(1, 're-2', $second)]));

        $run = $this->importFrom($source);

        $this->assertSame($kept, $this->broughtRegistration($source, 're-1')->getAttributes(), 'The one brought is left as it is.');
        $this->assertNull($this->registrationLink($source, 're-2'), 'Nothing is brought to it.');
        $this->assertContains(['events', 'ev-1', ImportedRegistrations::EVENT_CANCELED_HERE, null], $this->differencesOf($run));
        $this->assertSame([0, 1, 2], [$run->madeCount, $run->unchangedCount, $run->refusedCount], 'The event and the one not brought refused; the linked one unchanged.');
    }

    public function test_a_change_of_guests_at_the_source_brings_them_up_to_date_and_nothing_else(): void
    {
        $source = $this->sessionSource();
        [, $reference] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference, 1)));
        $this->importFrom($source);
        $before = $this->broughtRegistration($source, 're-1')->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference, 3)));

        $run = $this->importFrom($source);

        $after = $this->broughtRegistration($source, 're-1')->getAttributes();
        $this->assertSame([1, 3], [$before['guest_count'], $after['guest_count']]);
        unset($before['guest_count'], $before['updated_at'], $after['guest_count'], $after['updated_at']);
        $this->assertSame($before, $after, 'Nothing else changes.');
        $this->assertSame(1, $run->changedCount);
        $this->assertSame(4, $this->seatsTaken($this->broughtSession($source, 'ev-1')));
    }

    public function test_a_registration_the_events_list_no_longer_gives_is_canceled_here_by_the_system_and_listed_by_its_person(): void
    {
        $source = $this->sessionSource();
        [$person, $reference] = $this->linkedPerson($source);
        [, $other] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [...self::registration(0, 're-1', $reference), ...self::registration(1, 're-2', $other)]));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-2', $other)));

        $run = $this->importFrom($source);

        $gone = $this->broughtRegistration($source, 're-1');
        $this->assertNotNull($gone->canceled_at);
        $this->assertSame([Registrations::BROUGHT_CANCEL_REASON, null], [$gone->cancel_reason, $gone->canceled_by_person_id], 'Canceled by the system, as one the source canceled.');
        $this->assertSame(ImportLinkEnd::Gone, $this->registrationLink($source, 're-1')?->end_type);
        $this->assertContains([ImportedRegistrations::LINE_TYPE, 're-1', ImportedRegistrations::GONE, $person->id], $this->differencesOf($run));
        $this->assertNull($this->broughtRegistration($source, 're-2')->canceled_at);
    }

    public function test_a_registration_gone_from_the_list_whose_person_was_checked_in_here_is_left_and_listed(): void
    {
        $source = $this->sessionSource();
        [$person, $reference] = $this->linkedPerson($source);
        [, $other] = $this->linkedPerson($source);
        $start = $this->moment(1);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [...self::registration(0, 're-1', $reference), ...self::registration(1, 're-2', $other)]));
        $this->importFrom($source);
        $registration = $this->broughtRegistration($source, 're-1');
        $this->checkedInHere($source, $registration);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-2', $other)));

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtRegistration($source, 're-1')->canceled_at, 'A check-in is this system\'s act on the record.');
        $this->assertNull($this->registrationLink($source, 're-1')?->ended_at);
        $this->assertContains([ImportedRegistrations::LINE_TYPE, 're-1', ImportedRegistrations::GONE_CHECKED_IN, $person->id], $this->differencesOf($run));
    }

    public function test_a_registration_gone_from_the_list_of_an_event_that_has_ended_is_kept_as_history_with_no_line(): void
    {
        // A source that gives no outlines reads every event in full on every run, an ended one included.
        $source = $this->source(['readsEvents']);
        $this->markEventTags($source, ['Imported Topic']);
        [, $reference] = $this->linkedPerson($source);
        [, $other] = $this->linkedPerson($source);
        $start = $this->moment(-5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [...self::registration(0, 're-1', $reference), ...self::registration(1, 're-2', $other)]));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-2', $other)));

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtRegistration($source, 're-1')->canceled_at, 'Nothing of it changes.');
        $this->assertSame(ImportLinkEnd::Gone, $this->registrationLink($source, 're-1')?->end_type, 'Its link ends, so it is counted no more.');
        $this->assertSame([], array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[1] === 're-1')));
    }

    public function test_a_registration_the_source_cancels_whose_person_was_checked_in_here_is_left_and_listed(): void
    {
        $source = $this->sessionSource();
        [$person, $reference] = $this->linkedPerson($source);
        $start = $this->moment(1);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference)));
        $this->importFrom($source);
        $registration = $this->broughtRegistration($source, 're-1');
        $this->checkedInHere($source, $registration);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference, canceled: true)));

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtRegistration($source, 're-1')->canceled_at, 'A check-in is this system\'s act on the record.');
        $this->assertContains([ImportedRegistrations::LINE_TYPE, 're-1', ImportedRegistrations::CANCELED_CHECKED_IN, $person->id], $this->differencesOf($run));
    }

    public function test_a_registration_the_source_cancels_of_an_event_that_has_ended_is_kept_as_history_with_no_line(): void
    {
        // A source that gives no outlines reads every event in full on every run, an ended one included.
        $source = $this->source(['readsEvents']);
        $this->markEventTags($source, ['Imported Topic']);
        [, $reference] = $this->linkedPerson($source);
        $start = $this->moment(-5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, self::registration(0, 're-1', $reference, canceled: true)));

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtRegistration($source, 're-1')->canceled_at, 'Nothing of it changes.');
        $this->assertSame([], array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[1] === 're-1')));
    }

    public function test_a_run_again_with_nothing_changed_writes_nothing(): void
    {
        $source = $this->sessionSource();
        [, $reference] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), self::registration(0, 're-1', $reference, 1)));
        $this->importFrom($source);
        $audits = $this->rows('audit_entries');
        $registrations = $this->rows('registrations');

        $second = $this->importFrom($source);

        $this->assertSame([$audits, $registrations], [$this->rows('audit_entries'), $this->rows('registrations')]);
        $this->assertSame([0, 0, 2], [$second->madeCount, $second->changedCount, $second->unchangedCount]);
    }

    public function test_a_dry_run_writes_no_registration_and_no_link(): void
    {
        $source = $this->sessionSource();
        [, $reference] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), self::registration(0, 're-1', $reference)));
        $registrations = $this->rows('registrations');

        $run = $this->importFrom($source, dryRun: true);

        $this->assertSame($registrations, $this->rows('registrations'));
        $this->assertNull($this->registrationLink($source, 're-1'));
        $this->assertContains([ImportedRegistrations::COMPARED, 1, 1], $this->comparison($run), 'It compares what a real run would leave.');
    }

    public function test_the_comparison_counts_the_registrations_those_made_here_and_those_checked_in(): void
    {
        $source = $this->sessionSource();
        [, $first] = $this->linkedPerson($source);
        [, $second] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [
            ImportFields::REGISTRATION_COUNT => 3,
            ImportFields::CHECKED_IN_COUNT => 2,
            ...self::registration(0, 're-1', $first),
            ...self::registration(1, 're-2', $second),
        ]));
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-1');
        $made = $this->people->person();
        $this->registerHere($session, $made);

        $run = $this->importFrom($source);

        $comparison = $this->comparison($run);
        $this->assertContains([ImportedRegistrations::COMPARED, 3, 2], $comparison);
        $this->assertContains([ImportedRegistrations::MADE_HERE, 0, 1], $comparison);
        $this->assertContains([ImportedRegistrations::CHECKED_IN, 2, 0], $comparison, 'No check-in is brought.');
    }

    /**
     * A source of the test's own that reads people, memberships and sessions, and gives outlines, whose
     * sessions are events of type Event.
     */
    private function sessionSource(): InstalledPlugin
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        // The events' tag marks an event of type Event, so none is a class.
        $this->markEventTags($source, ['Imported Topic']);

        return $source;
    }

    /**
     * A person here linked to a source's person.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return array{0: Person, 1: string} The person, and the source's id for them.
     */
    private function linkedPerson(InstalledPlugin $source): array
    {
        $person = $this->people->person();
        $reference = 'pe-'.$this->tail();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($this->pluginId($source), ImportLinkType::Person, $reference, $person->id));

        return [$person, $reference];
    }

    /**
     * The fields of one registration of a session.
     *
     * @param  int  $index  Its place in the session's list, from 0.
     * @param  string  $externalId  The source's id for it.
     * @param  string  $personRef  The source's id for its person.
     * @param  int  $guests  Its guests.
     * @param  bool  $canceled  Whether it was canceled.
     * @return array<string, string|int|bool>
     */
    private static function registration(int $index, string $externalId, string $personRef, int $guests = 0, bool $canceled = false): array
    {
        return [
            ImportFields::registrationField($index, ImportFields::REGISTRATION_ID) => $externalId,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_PERSON) => $personRef,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_GUESTS) => $guests,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_CANCELED) => $canceled,
        ];
    }

    /**
     * A session as a source holds it in full: for everyone, both prices, twelve seats, a tag, two hours long.
     *
     * @param  string  $externalId  The source's id.
     * @param  CarbonImmutable  $start  Its start.
     * @param  array<string, string|int|bool>  $more  Fields that replace or add to these.
     */
    private static function sessionRecord(string $externalId, CarbonImmutable $start, array $more = []): ImportedRecord
    {
        return new ImportedRecord(ImportType::Events, $externalId, [
            ImportFields::TITLE => "Sample Gathering {$externalId}",
            ImportFields::DESCRIPTION => 'A sample description.',
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => 1500,
            ImportFields::NONMEMBER_PRICE => 2500,
            ImportFields::SEAT_LIMIT => 12,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => 'Imported Topic',
            ...$more,
        ]);
    }

    /**
     * A registration made here for a session, at no charge, as an admin gives one: a row of its own, which no
     * link names.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  Who is registered.
     */
    private function registerHere(Session $session, Person $person): void
    {
        $registration = new Registration([
            'session_id' => $session->id,
            'pricing_level_id' => $this->app->make(SessionRepository::class)->rulesOf($session)->first()->key,
            'person_id' => $person->id,
            'registered_by_person_id' => $person->id,
            'price_for' => SessionPriceFor::Member,
            'price_amount' => 0,
            'price_currency' => 'USD',
            'without_charge' => true,
            'reason' => 'Given at the desk.',
            'guest_count' => 0,
            'confirmed_at' => CarbonImmutable::now(),
        ]);
        DB::transaction(static fn (): bool => $registration->save());
    }

    /**
     * The seats a session's registrations take.
     *
     * @param  Session  $session  The session.
     */
    private function seatsTaken(Session $session): int
    {
        return $this->app->make(SeatsTaken::class)->of([$session->id])[$session->id];
    }

    /**
     * The source's plugin record.
     *
     * @param  InstalledPlugin  $source  The source.
     */
    private function pluginId(InstalledPlugin $source): int
    {
        return $source->recordId ?? throw new \LogicException('A source installed is on record.');
    }

    /**
     * The session a source's record was brought as.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for it.
     */
    private function broughtSession(InstalledPlugin $source, string $externalId): Session
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Event->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Session::class)->whereKey($link->session_id)->sole();
    }

    /**
     * The link of a source's registration; null where none.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for it.
     */
    private function registrationLink(InstalledPlugin $source, string $externalId): ?ImportLink
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Registration->value)->where('source_reference', $externalId)->first();
    }

    /**
     * Check the person in here, as a check-in that waits on nothing. The service writes the moment of the
     * check-in only once the person is current in every document the session asks signed, which is the
     * agreements part's rule and not this test's point, so the test states the check-in outright.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  Registration  $registration  The registration the import brought.
     */
    private function checkedInHere(InstalledPlugin $source, Registration $registration): void
    {
        $checkIn = $this->app->make(CheckIns::class)->checkIn($this->broughtSession($source, 'ev-1'), $registration, false, true, ActedBy::system(), null, true);
        $this->assertInstanceOf(CheckIn::class, $checkIn);
        $this->actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => $checkIn->forceFill(['checked_in_at' => $checkIn->arrived_at])->save()));
    }

    /**
     * The registration a source's registration was brought as.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for it.
     */
    private function broughtRegistration(InstalledPlugin $source, string $externalId): Registration
    {
        $link = $this->registrationLink($source, $externalId);
        $this->assertNotNull($link);

        return $this->stored(Registration::class)->whereKey($link->registration_id)->sole();
    }

    /**
     * A moment some days from now, at six in the evening in universal time, to the second.
     *
     * @param  int  $days  How many days on; negative goes back.
     */
    private function moment(int $days): CarbonImmutable
    {
        return CarbonImmutable::now()->utc()->addDays($days)->setTime(18, 0);
    }

    /**
     * Lines as type, reference and reason.
     *
     * @param  list<UnplacedEntry>  $entries  The lines.
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function lines(array $entries): array
    {
        return array_map(static fn (UnplacedEntry $entry): array => [$entry->type, $entry->sourceReference, $entry->reason], $entries);
    }
}
