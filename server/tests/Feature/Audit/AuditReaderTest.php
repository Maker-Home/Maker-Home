<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\AuditReadAllowance;
use App\Contracts\RandomSource;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\Audit\AuditPath;
use App\Services\Audit\AuditReader;
use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonRecordReferences;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedNote;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The trail is read by record, by person and by time, a page at a time, and each caller is shown only
 * what the permission answer handed in allows (docs/design.md AUD-7, AUD-9).
 */
final class AuditReaderTest extends TestCase
{
    private FakeActorContext $actors;

    private AuditReader $reader;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->actors = new FakeActorContext(FakeActorContext::person());
        $this->app->instance(ActorContext::class, $this->actors);
        $this->app->make(PersonFieldRecords::class)->add(AuditedThing::class);
        $this->reader = $this->app->make(AuditReader::class);
    }

    public function test_a_records_history_comes_newest_first_a_page_at_a_time(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'v0']));
        foreach ([1, 2, 3, 4] as $version) {
            DB::transaction(function () use ($thing, $version): void {
                $thing->name = 'v'.$version;
                $thing->save();
            });
        }
        $filter = AuditFilter::forRecord('auditedThing', $thing->public_id);
        $all = new FixedAuditReadAllowance(true);

        $first = $this->page($filter, $all, null, 2);
        $second = $this->page($filter, $all, $first->nextCursor, 2);
        $third = $this->page($filter, $all, $second->nextCursor, 2);

        $names = array_map(fn (AuditEntryView $entry): mixed => $this->change($entry, 'name')->after, [...$first->entries, ...$second->entries, ...$third->entries]);
        $this->assertSame(['v4', 'v3', 'v2', 'v1', 'v0'], $names);
        $this->assertNull($third->nextCursor);
        $this->assertSame(AuditAction::Created, $third->entries[0]->action);
        $this->assertSame($thing->public_id, $third->entries[0]->recordId);
        $this->assertSame('P3rsonActing000000000a', $third->entries[0]->actor->personId);
    }

    public function test_a_persons_history_holds_what_was_done_to_their_record_by_them_and_for_them(): void
    {
        $personId = 'P3rs0n'.bin2hex(random_bytes(8));
        $other = 'Oth3r'.bin2hex(random_bytes(8)).'x';
        $this->actors->actAs(FakeActorContext::person($personId));
        $byThem = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'by them']));
        $this->actors->actAs(FakeActorContext::commandLine($personId));
        $forThem = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'for them']));
        $this->actors->actAs(FakeActorContext::person($other));
        $notTheirs = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'not theirs']));

        $page = $this->page(AuditFilter::forPerson($personId, 'auditedThing'), new FixedAuditReadAllowance(true));
        $records = array_map(static fn (AuditEntryView $entry): string => $entry->recordId, $page->entries);

        $this->assertSame([$forThem->public_id, $byThem->public_id], $records);
        $this->assertNotContains($notTheirs->public_id, $records);

        $own = $this->page(AuditFilter::forPerson($byThem->public_id, 'auditedThing'), new FixedAuditReadAllowance(true));
        $this->assertSame([$byThem->public_id], array_map(static fn (AuditEntryView $entry): string => $entry->recordId, $own->entries));
    }

    public function test_a_span_of_time_holds_only_what_was_done_in_it(): void
    {
        $hour = now()->toImmutable()->utc()->addDays(400)->startOfHour();
        $this->travelTo($hour->addSeconds(306));
        $early = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'early']));
        $this->travel(1)->hours();
        $late = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'late']));

        $page = $this->page(AuditFilter::between($hour->toDateTimeImmutable(), $hour->addHour()->toDateTimeImmutable()), new FixedAuditReadAllowance(true));

        $records = array_map(static fn (AuditEntryView $entry): string => $entry->recordId, $page->entries);
        $this->assertContains($early->public_id, $records);
        $this->assertNotContains($late->public_id, $records);
        $place = array_search($early->public_id, $records, true);
        $this->assertIsInt($place);
        $this->assertSame($hour->addSeconds(306)->format(DATE_ATOM), $page->entries[$place]->at->format(DATE_ATOM));
    }

    public function test_sensitive_values_are_shown_only_where_the_answer_allows_and_secrets_never(): void
    {
        $shown = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'shown', 'contact_email' => 'shown@example.org', 'secret_hash' => 'hash-shown']));
        $hidden = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'hidden', 'contact_email' => 'hidden@example.org']));
        $allowance = new class($shown->public_id) implements AuditReadAllowance
        {
            /** @var list<array{string, VisibilityClass}> Each question asked: the person and the class. */
            public array $asked = [];

            /**
             * @param  string  $allowedId  The one person whose profile may be seen.
             */
            public function __construct(private readonly string $allowedId) {}

            /**
             * Only that person's profile.
             *
             * @param  string  $personId  The person.
             * @param  VisibilityClass  $class  The class.
             */
            #[\Override]
            public function maySee(string $personId, VisibilityClass $class): bool
            {
                $this->asked[] = [$personId, $class];

                return $personId === $this->allowedId && $class === VisibilityClass::Profile;
            }
        };

        $shownEntry = $this->page(AuditFilter::forRecord('auditedThing', $shown->public_id), $allowance)->entries[0];
        $hiddenEntry = $this->page(AuditFilter::forRecord('auditedThing', $hidden->public_id), $allowance)->entries[0];

        $email = $this->change($shownEntry, 'contactEmail');
        $this->assertTrue($email->shown);
        $this->assertSame('shown@example.org', $email->after);
        $this->assertFalse($email->hasBefore);
        $this->assertFalse($this->change($hiddenEntry, 'contactEmail')->shown);
        $this->assertNull($this->change($hiddenEntry, 'contactEmail')->after);
        $secret = $this->change($shownEntry, 'secretHash');
        $this->assertSame(AuditClass::Secret, $secret->auditClass);
        $this->assertFalse($secret->shown);
        $this->assertTrue($this->change($hiddenEntry, 'name')->shown);
        $this->assertSame([[$shown->public_id, VisibilityClass::Profile], [$hidden->public_id, VisibilityClass::Profile]], $allowance->asked);
    }

    public function test_a_value_of_a_record_that_belongs_to_a_person_is_read_for_the_person_it_belonged_to_at_each_entry(): void
    {
        $this->app->make(PersonFieldRecords::class)->add(AuditedNote::class);
        $first = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'first owner']));
        $second = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'second owner']));
        $note = DB::transaction(fn (): AuditedNote => Things::note(['audited_thing_id' => $first->id, 'text' => 'written for the first']));
        DB::transaction(function () use ($note, $second): void {
            $note->audited_thing_id = $second->id;
            $note->text = 'moved to the second';
            $note->save();
        });
        DB::transaction(function () use ($note): void {
            $note->text = 'still the second';
            $note->save();
        });
        DB::transaction(fn (): ?bool => $note->delete());
        $firstOnly = $this->onlyFor($first->public_id);

        $entries = $this->page(AuditFilter::forRecord('auditedNote', $note->public_id), $firstOnly)->entries;
        $shown = array_map(fn (AuditEntryView $entry): bool => $this->change($entry, 'text')->shown, $entries);

        $this->assertSame([AuditAction::Deleted, AuditAction::Updated, AuditAction::Updated, AuditAction::Created], array_map(static fn (AuditEntryView $entry): AuditAction => $entry->action, $entries));
        $this->assertSame([false, false, false, true], $shown);
        $this->assertSame('written for the first', $this->change($entries[3], 'text')->after);
        $everyone = $this->page(AuditFilter::forRecord('auditedNote', $note->public_id), new FixedAuditReadAllowance(true))->entries;
        $this->assertSame('still the second', $this->change($everyone[0], 'text')->before);
        $this->assertSame('moved to the second', $this->change($everyone[2], 'text')->after);
        $secondOnly = array_map(fn (AuditEntryView $entry): bool => $this->change($entry, 'text')->shown, $this->page(AuditFilter::forRecord('auditedNote', $note->public_id), $this->onlyFor($second->public_id))->entries);
        $this->assertSame([true, true, false, false], $secondOnly, 'The entry that moved the note to the second holds the value it had for the first, so only a caller who may see it on both reads it.');
    }

    public function test_a_sensitive_value_of_a_record_whose_fields_are_no_persons_is_shown_to_nobody(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'nobody\'s', 'contact_email' => 'nobody@example.org']));
        $this->app->instance(PersonFieldRecords::class, new PersonFieldRecords);
        $this->reader = $this->app->make(AuditReader::class);

        $entry = $this->page(AuditFilter::forRecord('auditedThing', $thing->public_id), new FixedAuditReadAllowance(true))->entries[0];

        $this->assertFalse($this->change($entry, 'contactEmail')->shown);
        $this->assertSame('nobody\'s', $this->change($entry, 'name')->after);
    }

    public function test_removed_values_read_as_absent_and_the_entries_stay(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'forgotten', 'contact_email' => 'forgotten@example.org']));
        DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', $thing->public_id));

        $entries = $this->page(AuditFilter::forRecord('auditedThing', $thing->public_id), new FixedAuditReadAllowance(true))->entries;

        $this->assertSame([AuditAction::SensitiveValuesRemoved, AuditAction::Created], array_map(static fn (AuditEntryView $entry): AuditAction => $entry->action, $entries));
        $this->assertFalse($this->change($entries[1], 'contactEmail')->shown);
        $this->assertSame('forgotten', $this->change($entries[1], 'name')->after);
    }

    public function test_a_kept_apart_value_that_does_not_decrypt_is_shown_without_values_and_logged_as_an_error_by_its_id(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'unreadable', 'contact_email' => 'unreadable@example.org']));
        $valueId = (string) DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->value('public_id');
        $log = new MemoryLogger;
        $stranger = new Keyring(MasterKey::fromText(($this->app->make(Keyring::class)->currentMasterVersion() + 1).':'.bin2hex(random_bytes(MasterKey::BYTES))), [], $this->app->make(RandomSource::class));
        $reader = new AuditReader($this->app->make(ConnectionResolverInterface::class), $stranger, $this->app->make(PersonFieldRecords::class), $log, $this->app->make(PersonRecordReferences::class), $this->app->make(CursorPager::class));

        $page = $reader->read(AuditFilter::forRecord('auditedThing', $thing->public_id), new FixedAuditReadAllowance(true));

        $this->assertInstanceOf(AuditPage::class, $page);
        $email = $this->change($page->entries[0], 'contactEmail');
        $this->assertFalse($email->shown);
        $this->assertNull($email->after);
        $this->assertTrue($this->change($page->entries[0], 'name')->shown);
        $this->assertSame([], $page->shownFor, 'Nobody is named as shown a value nobody was shown.');
        $this->assertTrue($log->has('error', 'A kept-apart value of the audit trail does not decrypt'));
        $this->assertSame($valueId, $log->entries()[0]['context']['valueId'] ?? null);
        $this->assertStringNotContainsString('unreadable@example.org', json_encode($log->entries(), JSON_THROW_ON_ERROR));
        DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', $thing->public_id));
    }

    public function test_a_cursor_the_trail_did_not_give_is_refused(): void
    {
        $filter = new AuditFilter;
        $allowance = new FixedAuditReadAllowance(false);

        $this->assertInstanceOf(Refusal::class, $this->reader->read($filter, $allowance, new PageRequest('not a cursor', 2)));
        $this->assertInstanceOf(Refusal::class, $this->reader->read($filter, $allowance, new PageRequest($this->app->make(CursorPager::class)->sliceCursorAfter('x', 0), 2)));
    }

    /**
     * An allowance that lets the caller see one person's fields alone.
     *
     * @param  string  $allowedId  The one person whose fields may be seen.
     */
    private function onlyFor(string $allowedId): AuditReadAllowance
    {
        return new readonly class($allowedId) implements AuditReadAllowance
        {
            /**
             * @param  string  $allowedId  The one person whose fields may be seen.
             */
            public function __construct(private string $allowedId) {}

            /**
             * Only that person's.
             *
             * @param  string  $personId  The person.
             * @param  VisibilityClass  $class  The class.
             */
            #[\Override]
            public function maySee(string $personId, VisibilityClass $class): bool
            {
                return $personId === $this->allowedId;
            }
        };
    }

    /**
     * Read a page that must not be refused.
     *
     * @param  AuditFilter  $filter  Which entries.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @param  ?string  $cursor  The cursor of the page before.
     * @param  int  $limit  The page size.
     */
    private function page(AuditFilter $filter, AuditReadAllowance $allowance, ?string $cursor = null, int $limit = 50): AuditPage
    {
        $page = $this->reader->read($filter, $allowance, new PageRequest($cursor, $limit));
        $this->assertInstanceOf(AuditPage::class, $page);

        return $page;
    }

    /**
     * One field's change in an entry.
     *
     * @param  AuditEntryView  $entry  The entry.
     * @param  string  $field  The field.
     */
    private function change(AuditEntryView $entry, string $field): AuditFieldChange
    {
        foreach ($entry->changes as $change) {
            if ($change->field === $field) {
                return $change;
            }
        }
        $this->fail("The entry has no change of {$field}.");
    }
}
