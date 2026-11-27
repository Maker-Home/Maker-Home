<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Events\EventPriceFor;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Events\Event;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventBook;
use App\Services\Imports\ImportedRegistrations;
use App\Services\Imports\ImportLinkColumns;
use App\Services\Imports\ImportLinks;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Events\EventInput;
use App\Support\Events\SeatsTaken;
use App\Support\Imports\ImportFields;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Registrations\RegistrationCanceled;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The registrations a source holds for its events (docs/design.md MIG-2, MIG-3, MIG-6, EVT-6): each one of
 * an event read in full is brought as a real registration here, given at no charge with its reason,
 * confirmed, and linked; one whose person is not placed is listed and brought by a later run once they are;
 * one the source cancels is canceled here and, given live again, is left with that cause listed; one
 * canceled here is left and counted refused; an event changed here, or whose own change is refused, still
 * has its registrations brought, and one canceled here has none brought and leaves those linked; one whose guests
 * change has them brought up to date, and one the event's list no longer gives is listed as gone and left;
 * a run again with nothing changed writes nothing; a dry run writes no registration; the comparison counts
 * the registrations, those made here and those checked in; and while a link cannot name a registration, a
 * run brings none and the lines count none here.
 */
final class ImportRegistrationsTest extends ImportsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_718101_link_an_imported_registration_to_its_registration.php';

    public function test_each_registration_of_an_event_is_brought_at_no_charge_confirmed_and_linked(): void
    {
        $source = $this->eventSource();
        [$first, $firstRef] = $this->linkedPerson($source);
        [$second, $secondRef] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [
            ...self::registration(0, 're-1', $firstRef, 2),
            ...self::registration(1, 're-2', $secondRef),
        ]));

        $run = $this->importFrom($source);

        $event = $this->broughtEvent($source, 'ev-1');
        $one = $this->broughtRegistration($source, 're-1');
        $this->assertSame([$event->id, $first->id, $first->id, 0, null, true, Registrations::BROUGHT_REASON, 2, null, null], [
            $one->event_id, $one->person_id, $one->registered_by_person_id, $one->price_amount, $one->invoice_id, $one->without_charge, $one->reason, $one->guest_count, $one->canceled_at, $one->completed_at,
        ]);
        $this->assertNotNull($one->confirmed_at, 'Confirmed at once.');
        $this->assertSame($second->id, $this->broughtRegistration($source, 're-2')->person_id);
        $this->assertSame(3, $run->madeCount, 'The event and its two registrations.');
        $this->assertContains([ImportedRegistrations::COMPARED, 2, 2], $this->comparison($run), 'The source gives no count, so its registrations not canceled are counted.');
    }

    public function test_a_registration_whose_person_is_not_placed_is_listed_and_a_later_run_brings_it_once_they_are(): void
    {
        $source = $this->eventSource();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), self::registration(0, 're-1', 'pe-later')));

        $first = $this->importFrom($source);

        $this->assertSame([[ImportedRegistrations::LINE_TYPE, 're-1', 'The person registered is not placed. It is a registration for the event ev-1.']], self::lines(array_values(array_filter($this->notPlacedOf($first), static fn (UnplacedEntry $entry): bool => $entry->type === ImportedRegistrations::LINE_TYPE))));
        $this->assertNull($this->registrationLink($source, 're-1'));
        $person = $this->people->person();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($this->pluginId($source), ImportLinkType::Person, 'pe-later', $person->id));

        $this->importFrom($source);

        $this->assertSame($person->id, $this->broughtRegistration($source, 're-1')->person_id);
    }

    public function test_a_registration_canceled_at_the_source_is_canceled_here_by_the_system_and_frees_its_seat(): void
    {
        $source = $this->eventSource();
        [, $reference] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, self::registration(0, 're-1', $reference)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, self::registration(0, 're-1', $reference, canceled: true)));

        $run = $this->importFrom($source);

        $registration = $this->broughtRegistration($source, 're-1');
        $this->assertNotNull($registration->canceled_at);
        $this->assertSame([Registrations::BROUGHT_CANCEL_REASON, null, null], [$registration->cancel_reason, $registration->canceled_by_person_id, $registration->refund_order_id]);
        $this->assertSame(1, $run->changedCount);
        $this->assertSame(0, $this->seatsTaken($this->broughtEvent($source, 'ev-1')));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, self::registration(0, 're-1', $reference)));
        $again = $this->importFrom($source);
        $this->assertContains([ImportedRegistrations::LINE_TYPE, 're-1', ImportedRegistrations::CANCELED_AT_SOURCE, null], $this->differencesOf($again), 'Given live again, it stays canceled, with the true cause, and every later run lists it so.');
    }

    public function test_a_registration_canceled_here_is_left_and_counted_refused(): void
    {
        $source = $this->eventSource();
        [, $reference] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), self::registration(0, 're-1', $reference)));
        $this->importFrom($source);
        $admin = $this->people->person();
        $canceled = $this->app->make(Registrations::class)->cancel($this->broughtRegistration($source, 're-1'), ActedBy::person($admin), true, 'Asked to cancel at the desk.');
        $this->assertInstanceOf(RegistrationCanceled::class, $canceled);

        $run = $this->importFrom($source);

        $registration = $this->broughtRegistration($source, 're-1');
        $this->assertSame(['Asked to cancel at the desk.', $admin->id], [$registration->cancel_reason, $registration->canceled_by_person_id]);
        $this->assertSame(1, $run->refusedCount);
        $this->assertContains([ImportedRegistrations::LINE_TYPE, 're-1', ImportedRegistrations::CANCELED_HERE, null], $this->differencesOf($run));
        $this->assertSame(1, $this->stored(Registration::class)->where('event_id', $registration->event_id)->count(), 'Nothing is brought in its place.');
    }

    public function test_an_event_changed_here_is_left_and_its_registrations_are_still_brought(): void
    {
        $source = $this->eventSource();
        [$person, $reference] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start));
        $this->importFrom($source);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->change($this->broughtEvent($source, 'ev-1'), new EventInput(['title'], title: 'Renamed here')));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, self::registration(0, 're-1', $reference)));

        $run = $this->importFrom($source);

        $this->assertSame('Renamed here', $this->broughtEvent($source, 'ev-1')->title);
        $this->assertSame($person->id, $this->broughtRegistration($source, 're-1')->person_id, 'Its registration is brought.');
        $this->assertSame([1, 1], [$run->madeCount, $run->refusedCount], 'The registration made; the event changed here, refused.');
    }

    public function test_an_event_whose_change_is_refused_is_undone_alone_and_its_registrations_are_brought(): void
    {
        $source = $this->eventSource();
        [$person, $reference] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start));
        $this->importFrom($source);
        $before = $this->broughtEvent($source, 'ev-1')->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start->addDay(), [ImportFields::TITLE => 'Renamed at the source', ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ...self::registration(0, 're-1', $reference)]));

        $run = $this->importFrom($source);

        $this->assertSame($before, $this->broughtEvent($source, 'ev-1')->getAttributes(), 'Nothing of the event is written.');
        $this->assertSame($person->id, $this->broughtRegistration($source, 're-1')->person_id, 'Its registration is brought.');
        $this->assertSame([1, 1, 0], [$run->madeCount, $run->unchangedCount, $run->changedCount], 'The registration made; the event unchanged.');
        $this->assertCount(1, array_filter($this->differencesOf($run), static fn (array $line): bool => $line[1] === 'ev-1' && str_starts_with($line[2], 'It differs here, and is not changed: ')), 'The event\'s refusal is listed.');
    }

    public function test_an_event_canceled_here_has_nothing_brought_and_its_brought_registrations_are_left(): void
    {
        $source = $this->eventSource();
        [, $first] = $this->linkedPerson($source);
        [, $second] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, self::registration(0, 're-1', $first)));
        $this->importFrom($source);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($this->broughtEvent($source, 'ev-1'), 'Canceled here.'));
        $kept = $this->broughtRegistration($source, 're-1')->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, [...self::registration(0, 're-1', $first, 2), ...self::registration(1, 're-2', $second)]));

        $run = $this->importFrom($source);

        $this->assertSame($kept, $this->broughtRegistration($source, 're-1')->getAttributes(), 'The one brought is left as it is.');
        $this->assertNull($this->registrationLink($source, 're-2'), 'Nothing is brought to it.');
        $this->assertContains(['events', 'ev-1', ImportedRegistrations::EVENT_CANCELED_HERE, null], $this->differencesOf($run));
        $this->assertSame([0, 1, 2], [$run->madeCount, $run->unchangedCount, $run->refusedCount], 'The event and the one not brought refused; the linked one unchanged.');
    }

    public function test_a_change_of_guests_at_the_source_brings_them_up_to_date_and_nothing_else(): void
    {
        $source = $this->eventSource();
        [, $reference] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, self::registration(0, 're-1', $reference, 1)));
        $this->importFrom($source);
        $before = $this->broughtRegistration($source, 're-1')->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, self::registration(0, 're-1', $reference, 3)));

        $run = $this->importFrom($source);

        $after = $this->broughtRegistration($source, 're-1')->getAttributes();
        $this->assertSame([1, 3], [$before['guest_count'], $after['guest_count']]);
        unset($before['guest_count'], $before['updated_at'], $after['guest_count'], $after['updated_at']);
        $this->assertSame($before, $after, 'Nothing else changes.');
        $this->assertSame(1, $run->changedCount);
        $this->assertSame(4, $this->seatsTaken($this->broughtEvent($source, 'ev-1')));
    }

    public function test_a_registration_the_events_list_no_longer_gives_is_listed_as_gone_and_left(): void
    {
        $source = $this->eventSource();
        [$person, $reference] = $this->linkedPerson($source);
        [, $other] = $this->linkedPerson($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, [...self::registration(0, 're-1', $reference), ...self::registration(1, 're-2', $other)]));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, self::registration(0, 're-2', $other)));

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtRegistration($source, 're-1')->canceled_at, 'Nothing is done.');
        $gone = DB::table('import_unplaced_records')->where('import_run_id', $run->id)->where('gone', true)->where('type', ImportedRegistrations::LINE_TYPE)->sole();
        $this->assertSame(['re-1', ImportedRegistrations::GONE, $person->id], [$gone->source_reference, $gone->reason, (int) $gone->person_id]);
    }

    public function test_a_run_again_with_nothing_changed_writes_nothing(): void
    {
        $source = $this->eventSource();
        [, $reference] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), self::registration(0, 're-1', $reference, 1)));
        $this->importFrom($source);
        $audits = $this->rows('audit_entries');
        $registrations = $this->rows('event_registrations');

        $second = $this->importFrom($source);

        $this->assertSame([$audits, $registrations], [$this->rows('audit_entries'), $this->rows('event_registrations')]);
        $this->assertSame([0, 0, 2], [$second->madeCount, $second->changedCount, $second->unchangedCount]);
    }

    public function test_a_dry_run_writes_no_registration_and_no_link(): void
    {
        $source = $this->eventSource();
        [, $reference] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), self::registration(0, 're-1', $reference)));
        $registrations = $this->rows('event_registrations');

        $run = $this->importFrom($source, dryRun: true);

        $this->assertSame($registrations, $this->rows('event_registrations'));
        $this->assertNull($this->registrationLink($source, 're-1'));
        $this->assertContains([ImportedRegistrations::COMPARED, 1, 1], $this->comparison($run), 'It compares what a real run would leave.');
    }

    public function test_the_comparison_counts_the_registrations_those_made_here_and_those_checked_in(): void
    {
        $source = $this->eventSource();
        [, $first] = $this->linkedPerson($source);
        [, $second] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [
            ImportFields::REGISTRATION_COUNT => 3,
            ImportFields::CHECKED_IN_COUNT => 2,
            ...self::registration(0, 're-1', $first),
            ...self::registration(1, 're-2', $second),
        ]));
        $this->importFrom($source);
        $event = $this->broughtEvent($source, 'ev-1');
        $made = $this->people->person();
        $this->registerHere($event, $made);

        $run = $this->importFrom($source);

        $comparison = $this->comparison($run);
        $this->assertContains([ImportedRegistrations::COMPARED, 3, 2], $comparison);
        $this->assertContains([ImportedRegistrations::MADE_HERE, 0, 1], $comparison);
        $this->assertContains([ImportedRegistrations::CHECKED_IN, 2, 0], $comparison, 'No check-in is brought.');
    }

    public function test_the_migration_runs_again_holds_a_registrations_link_to_its_registration_and_while_it_is_pending_none_is_brought(): void
    {
        $source = $this->eventSource();
        [, $reference] = $this->linkedPerson($source);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), self::registration(0, 're-1', $reference)));
        $this->importFrom($source);
        $link = $this->registrationLink($source, 're-1');
        $this->assertNotNull($link);
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration): void {
                $migration->up();
                $migration->up();
            });
            $this->app->make(MigrationWindow::class)->during(static function () use ($link): void {
                DB::table('import_links')->where('id', $link->id)->update(['event_registration_id' => null]);
            });
            $this->fail('The check holds a registration\'s link to its registration.');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('import_links_one_local_record', $refused->getMessage());
        } finally {
            DB::rollBack();
        }
        $this->held->hold($source->name(), self::eventRecord('ev-2', $this->moment(6), self::registration(0, 're-2', $reference)));
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE import_links DROP COLUMN event_registration_id');
                DB::statement("DELETE FROM import_links WHERE type = 'registration'");
            });
            $this->app->forgetInstance(ImportLinkColumns::class);

            $run = $this->importFrom($source);

            $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $this->broughtEvent($source, 'ev-2')->id)->count(), 'No registration is brought.');
            $this->assertContains([ImportedRegistrations::COMPARED, 2, 0], $this->comparison($run));
            $this->assertContains([ImportedRegistrations::MADE_HERE, 0, 0], $this->comparison($run), 'The lines count none here.');
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(ImportLinkColumns::class);
        }
    }

    /**
     * A source of the test's own that reads people, memberships and events, and gives outlines.
     */
    private function eventSource(): InstalledPlugin
    {
        return $this->source(['readsEvents', 'readsOutlines']);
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
     * The fields of one registration of an event.
     *
     * @param  int  $index  Its place in the event's list, from 0.
     * @param  string  $outsideId  The source's id for it.
     * @param  string  $personRef  The source's id for its person.
     * @param  int  $guests  Its guests.
     * @param  bool  $canceled  Whether it was canceled.
     * @return array<string, string|int|bool>
     */
    private static function registration(int $index, string $outsideId, string $personRef, int $guests = 0, bool $canceled = false): array
    {
        return [
            ImportFields::registrationField($index, ImportFields::REGISTRATION_ID) => $outsideId,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_PERSON) => $personRef,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_GUESTS) => $guests,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_CANCELED) => $canceled,
        ];
    }

    /**
     * An event as a source holds it in full: for everyone, both prices, twelve seats, a tag and one meeting.
     *
     * @param  string  $outsideId  The source's id.
     * @param  CarbonImmutable  $start  Its meeting's start.
     * @param  array<string, string|int|bool>  $more  Fields that replace or add to these.
     */
    private static function eventRecord(string $outsideId, CarbonImmutable $start, array $more = []): ImportedRecord
    {
        return new ImportedRecord(ImportType::Events, $outsideId, [
            ImportFields::TITLE => "Sample Gathering {$outsideId}",
            ImportFields::DESCRIPTION => 'A sample description.',
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => 1500,
            ImportFields::NONMEMBER_PRICE => 2500,
            ImportFields::SEAT_LIMIT => 12,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::meetingField(0, ImportFields::STARTS_AT) => $start->format(\DateTimeInterface::ATOM),
            ImportFields::meetingField(0, ImportFields::ENDS_AT) => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => 'Imported Topic',
            ...$more,
        ]);
    }

    /**
     * A registration made here for an event, at no charge, as an admin gives one: a row of its own, which no
     * link names.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  Who is registered.
     */
    private function registerHere(Event $event, Person $person): void
    {
        $registration = new Registration([
            'event_id' => $event->id,
            'pricing_level_id' => $this->app->make(EventBook::class)->rulesOf($event)->first()->key,
            'person_id' => $person->id,
            'registered_by_person_id' => $person->id,
            'price_for' => EventPriceFor::Member,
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
     * The seats an event's registrations take.
     *
     * @param  Event  $event  The event.
     */
    private function seatsTaken(Event $event): int
    {
        return $this->app->make(SeatsTaken::class)->of([$event->id])[$event->id];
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
     * The event a source's record was brought as.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $outsideId  The source's id for it.
     */
    private function broughtEvent(InstalledPlugin $source, string $outsideId): Event
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Event->value)->where('source_reference', $outsideId)->sole();

        return $this->stored(Event::class)->whereKey($link->event_id)->sole();
    }

    /**
     * The link of a source's registration; null where none.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $outsideId  The source's id for it.
     */
    private function registrationLink(InstalledPlugin $source, string $outsideId): ?ImportLink
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Registration->value)->where('source_reference', $outsideId)->first();
    }

    /**
     * The registration a source's registration was brought as.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $outsideId  The source's id for it.
     */
    private function broughtRegistration(InstalledPlugin $source, string $outsideId): Registration
    {
        $link = $this->registrationLink($source, $outsideId);
        $this->assertNotNull($link);

        return $this->stored(Registration::class)->whereKey($link->event_registration_id)->sole();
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
