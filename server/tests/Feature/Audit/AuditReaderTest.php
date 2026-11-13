<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\AuditReadAllowance;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Services\Audit\AuditPath;
use App\Services\Audit\AuditReader;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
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
        $second = $this->page($filter, $all, $first->nextBefore, 2);
        $third = $this->page($filter, $all, $second->nextBefore, 2);

        $names = array_map(fn (AuditEntryView $entry): mixed => $this->change($entry, 'name')->after, [...$first->entries, ...$second->entries, ...$third->entries]);
        $this->assertSame(['v4', 'v3', 'v2', 'v1', 'v0'], $names);
        $this->assertNull($third->nextBefore);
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
            /**
             * @param  string  $allowedId  The one record whose kept-apart values may be seen.
             */
            public function __construct(private readonly string $allowedId) {}

            /**
             * Only that record's.
             *
             * @param  string  $recordKind  The kind of record.
             * @param  string  $recordPublicId  The record's public id.
             */
            #[\Override]
            public function maySeeSensitiveValues(string $recordKind, string $recordPublicId): bool
            {
                return $recordPublicId === $this->allowedId;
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

    public function test_a_page_out_of_range_is_refused(): void
    {
        $filter = new AuditFilter;
        $allowance = new FixedAuditReadAllowance(false);

        $this->assertInstanceOf(Refusal::class, $this->reader->read($filter, $allowance, null, 0));
        $this->assertInstanceOf(Refusal::class, $this->reader->read($filter, $allowance, null, 201));
        $this->assertInstanceOf(Refusal::class, $this->reader->read($filter, $allowance, 0));
    }

    /**
     * Read a page that must not be refused.
     *
     * @param  AuditFilter  $filter  Which entries.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @param  ?int  $before  The position to read before.
     * @param  int  $limit  The page size.
     */
    private function page(AuditFilter $filter, AuditReadAllowance $allowance, ?int $before = null, int $limit = 50): AuditPage
    {
        $page = $this->reader->read($filter, $allowance, $before, $limit);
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
