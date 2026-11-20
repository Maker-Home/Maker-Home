<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportRequest;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\ImportType;
use App\Models\EventCategories\EventCategory;
use App\Models\Events\Event;
use App\Models\Events\EventAgeLine;
use App\Models\Events\EventCategoryLink;
use App\Models\Events\EventMeeting;
use App\Models\Imports\ImportedDocument;
use App\Models\Imports\ImportLink;
use App\Services\Audit\MigrationWindow;
use App\Services\EventCategories\EventCategories;
use App\Services\Events\EventBook;
use App\Services\Imports\EventImport;
use App\Services\Imports\ImportComparison;
use App\Services\Imports\ImportEngine;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingInput;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The import of a source's events (docs/design.md MIG-6, MIG-22, MIG-23, EVT-1, EVT-6, EVT-28, EVT-29): each
 * event is made a live general event, a place elsewhere with the source's words, its meetings, its seat
 * limit, its two prices and its categories, published, or a draft where the source shows it to its admins
 * alone; a tag finds its category by name in any case or makes one, and a retired category's brings none;
 * an event with no tag, no place or no end is listed not placed; a second run with nothing changed changes
 * nothing, a change at the source changes the event and a move gives its reason, and a change refused is a
 * difference; an event gone is listed and left; an ended event is read once after its end, and again when
 * its end moves; a run past its share leaves events to bring that the next brings, the events not brought yet
 * before the linked ones, and those a run could not place after them; a run that changes who can come keeps the age lines set here; a dry run writes nothing;
 * nothing is announced, told, listed or charged; an event made here is never touched; only the import
 * brings an event; and while a link cannot name an event, no event is read.
 */
final class ImportEventsTest extends ImportsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_713101_link_an_imported_event_to_its_event.php';

    /** How many ended events the large source holds: more than one group of a run's full read. */
    private const int ENDED_EVENTS = 30;

    /** How many groups of a run's full read the events still to come fill. */
    private const int COMING_GROUPS = 3;

    /** How many events still to come the source gives that can never be placed, and how many that can. */
    private const int EACH_SORT = 30;

    /** How far the clock moves at each read in full of the large source: more than a run's share at once. */
    private const int SLOW_SECONDS = 31;

    public function test_an_event_is_made_a_published_general_event_that_registers_here_with_its_place_meetings_seats_prices_and_categories(): void
    {
        $source = $this->eventSource();
        $tail = $this->tail();
        $start = $this->moment(10);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, ['tags.0' => "Workshops {$tail}", 'tags.1' => "Evenings {$tail}"], 2));

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $event = $this->broughtEvent($source, 'ev-1');
        $this->assertNull($event->course_id, 'A general event.');
        $this->assertNotNull($event->published_at);
        $this->assertSame(['Sample Event ev-1', 'A sample description.', EventPlaceType::Elsewhere, 'The sample hall', null], [$event->title, $event->description, $event->place_type, $event->place_words, $event->area_id]);
        $this->assertSame([EventAudience::Everyone, EventRegistration::Here, 12, 1500, 2500], [$event->audience, $event->registration, $event->seat_limit, $event->member_price_amount, $event->nonmember_price_amount]);
        $this->assertSame([[$start->getTimestamp(), $start->addHours(2)->getTimestamp()], [$start->addDays(7)->getTimestamp(), $start->addDays(7)->addHours(2)->getTimestamp()]], $this->meetingsOf($event));
        $this->assertSame(["Evenings {$tail}", "Workshops {$tail}"], $this->categoryNames($event));
        $this->assertSame(1, $run->madeCount);
        $comparison = $this->comparison($run);
        $this->assertContains(['events', 1, 1], $comparison);
        $this->assertContains(['events here that the source no longer gives', 0, 0], $comparison);
        $this->assertContains([ImportComparison::EVENTS_TO_BRING, 0, 0], $comparison);
    }

    public function test_a_tag_finds_its_category_in_another_case_and_a_new_one_makes_its_category(): void
    {
        $source = $this->eventSource();
        $tail = $this->tail();
        $existing = $this->categories()->create("Woodworking {$tail}");
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), ['tags.0' => "  woodworking {$tail}  ", 'tags.1' => "Brand New {$tail}"]));

        $this->importFrom($source);

        $event = $this->broughtEvent($source, 'ev-1');
        $this->assertSame(["Brand New {$tail}", "Woodworking {$tail}"], $this->categoryNames($event));
        $this->assertTrue($this->stored(EventCategoryLink::class)->where('event_id', $event->id)->where('event_category_id', $existing->id)->exists(), 'The category in use of that name, in another case.');
        $this->assertSame(1, $this->stored(EventCategory::class)->where('name', 'like', "%{$tail}")->where('name', "Brand New {$tail}")->count(), 'One category is made for the new tag.');
    }

    public function test_a_retired_categorys_tag_brings_none_and_an_event_left_with_none_is_not_placed(): void
    {
        $source = $this->eventSource();
        $tail = $this->tail();
        $retired = $this->categories()->retire($this->categories()->create("Old Topic {$tail}"));
        $this->held->hold(
            $source->name(),
            self::eventRecord('ev-both', $this->moment(5), ['tags.0' => "Old Topic {$tail}", 'tags.1' => "Fresh Topic {$tail}"]),
            self::eventRecord('ev-only', $this->moment(6), ['tags.0' => "old topic {$tail}"]),
        );

        $run = $this->importFrom($source);

        $this->assertSame(["Fresh Topic {$tail}"], $this->categoryNames($this->broughtEvent($source, 'ev-both')));
        $this->assertSame(1, $this->stored(EventCategory::class)->where('name', "Old Topic {$tail}")->count(), 'No category is made beside the retired one.');
        $this->assertNotNull($retired->retired_at);
        $this->assertContains(['events', 'ev-only', 'It has no tag, and an event here names at least one category.'], self::lines($this->notPlacedOf($run)));
        $this->assertNull($this->links()->where('source_reference', 'ev-only')->where('plugin_id', $source->recordId)->first());
    }

    public function test_an_event_with_no_tag_no_place_or_no_end_is_listed_not_placed(): void
    {
        $source = $this->eventSource();
        $start = $this->moment(5);
        $noTag = self::eventRecord('ev-no-tag', $start);
        $noTag = new ImportedRecord(ImportType::Events, 'ev-no-tag', array_filter($noTag->fields, static fn (string $name): bool => ! str_starts_with($name, 'tags.'), ARRAY_FILTER_USE_KEY));
        $noPlace = self::eventRecord('ev-no-place', $start, [ImportFields::PLACE => null]);
        $noEnd = self::eventRecord('ev-no-end', $start, [ImportFields::ENDS_AT => null]);
        $this->held->hold($source->name(), $noTag, $noPlace, $noEnd);

        $run = $this->importFrom($source);

        $this->assertSame([
            ['events', 'ev-no-tag', 'It has no tag, and an event here names at least one category.'],
            ['events', 'ev-no-place', 'It gives no place.'],
            ['events', 'ev-no-end', 'It gives no end.'],
        ], self::lines($this->notPlacedOf($run)));
        $this->assertSame([], array_values(array_filter($this->eventRequests($source), static fn (ImportRequest $request): bool => in_array('ev-no-end', $request->onlyRecords ?? [], true))), 'An outline that gives no end is never read in full.');
        $this->assertSame(0, $this->links()->where('plugin_id', $source->recordId)->count());
    }

    public function test_an_event_the_source_shows_to_its_admins_alone_is_made_a_draft(): void
    {
        $source = $this->eventSource();
        $this->held->hold($source->name(), self::eventRecord('ev-admins', $this->moment(5), [ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS]));

        $this->importFrom($source);

        $event = $this->broughtEvent($source, 'ev-admins');
        $this->assertNull($event->published_at, 'A draft, never published.');
        $this->assertSame(EventAudience::Members, $event->audience);
    }

    public function test_how_a_person_comes_is_here_with_the_prices_given_and_none_without_a_price(): void
    {
        $source = $this->source(['readsEvents']);
        $start = $this->moment(5);
        $this->held->hold(
            $source->name(),
            self::eventRecord('ev-both', $start),
            self::eventRecord('ev-member', $start, [ImportFields::AUDIENCE => ImportFields::AUDIENCE_MEMBERS, ImportFields::NONMEMBER_PRICE => null]),
            self::eventRecord('ev-free', $start, [ImportFields::MEMBER_PRICE => null, ImportFields::NONMEMBER_PRICE => null, ImportFields::SEAT_LIMIT => null]),
            self::eventRecord('ev-everyone-member-only', $start, [ImportFields::NONMEMBER_PRICE => null]),
        );

        $run = $this->importFrom($source);

        $both = $this->broughtEvent($source, 'ev-both');
        $member = $this->broughtEvent($source, 'ev-member');
        $free = $this->broughtEvent($source, 'ev-free');
        $this->assertSame([EventRegistration::Here, 1500, 2500], [$both->registration, $both->member_price_amount, $both->nonmember_price_amount]);
        $this->assertSame([EventRegistration::Here, 1500, null], [$member->registration, $member->member_price_amount, $member->nonmember_price_amount], 'A price not given is not offered.');
        $this->assertSame([EventRegistration::None, null], [$free->registration, $free->seat_limit]);
        $this->assertSame([[
            'events',
            'ev-everyone-member-only',
            'This event lacks what publishing it needs. It is for everyone and people register here, so it needs a nonmember\'s price, zero where it is free.',
        ]], self::lines($this->notPlacedOf($run)), 'The checks of publishing refuse it, in their words.');
        $this->assertSame([], array_values(array_filter($this->eventRequests($source), static fn (ImportRequest $request): bool => $request->outline)), 'A source that gives no outline is read in full.');
    }

    public function test_a_second_run_with_nothing_changed_changes_nothing(): void
    {
        $source = $this->eventSource();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [], 2));
        $this->importFrom($source);
        $event = $this->broughtEvent($source, 'ev-1');
        $before = [$event->getAttributes(), $this->meetingRows($event), $this->categoryNames($event)];
        $audits = $this->rows('audit_entries');

        $second = $this->importFrom($source);

        $after = $this->broughtEvent($source, 'ev-1');
        $this->assertSame($before, [$after->getAttributes(), $this->meetingRows($after), $this->categoryNames($after)]);
        $this->assertSame([0, 0, 1], [$second->madeCount, $second->changedCount, $second->unchangedCount]);
        $this->assertSame([], $this->differencesOf($second));
        $this->assertSame($audits, $this->rows('audit_entries'), 'Nothing is written.');
    }

    public function test_a_change_at_the_source_changes_the_event_and_a_move_gives_its_reason(): void
    {
        $source = $this->eventSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start));
        $this->importFrom($source);
        $meeting = $this->meetingRows($this->broughtEvent($source, 'ev-1'))[0];
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start->addDay(), [ImportFields::TITLE => 'Sample Event renamed', ImportFields::SEAT_LIMIT => 20]));

        $run = $this->importFrom($source);

        $event = $this->broughtEvent($source, 'ev-1');
        $this->assertSame([1, 0], [$run->changedCount, $run->madeCount]);
        $this->assertSame(['Sample Event renamed', 20, EventImport::MOVE_REASON], [$event->title, $event->seat_limit, $event->move_reason]);
        $this->assertNotNull($event->moved_at);
        $this->assertSame([[$meeting[0], $start->addDay()->getTimestamp()]], array_map(static fn (array $row): array => [$row[0], $row[1]], $this->meetingRows($event)), 'The meeting is moved, keeping its row.');
    }

    public function test_a_change_refused_changes_nothing_and_is_a_difference(): void
    {
        $source = $this->eventSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start));
        $this->importFrom($source);
        $before = $this->broughtEvent($source, 'ev-1')->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, [ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ImportFields::TITLE => 'Another title']));

        $run = $this->importFrom($source);

        $this->assertSame($before, $this->broughtEvent($source, 'ev-1')->getAttributes(), 'Nothing of it changes, its title included.');
        $this->assertSame([['events', 'ev-1', 'It differs here, and is not changed: The source shows it to its admins alone, and a published event is never taken back. Cancel it here if it should not be shown.', null]], $this->differencesOf($run));
        $this->assertSame(0, $run->changedCount);
    }

    public function test_an_event_the_source_no_longer_gives_is_listed_and_left(): void
    {
        $source = $this->eventSource();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5)));
        $this->importFrom($source);
        $this->held->clear($source->name());

        $run = $this->importFrom($source);

        $event = $this->broughtEvent($source, 'ev-1');
        $this->assertNotNull($event->published_at);
        $this->assertNull($event->canceled_at, 'Nothing is done to it.');
        $this->assertContains(['events here that the source no longer gives', 0, 1], $this->comparison($run));
        $gone = DB::table('import_unplaced_records')->where('import_run_id', $run->id)->where('gone', true)->get(['type', 'source_reference'])->map(static fn (object $row): array => [$row->type, $row->source_reference])->all();
        $this->assertSame([['events', 'ev-1']], $gone);
    }

    public function test_an_ended_event_is_read_in_full_once_after_its_end_and_again_when_its_end_moves(): void
    {
        $source = $this->eventSource();
        $start = $this->moment(-10);
        $this->held->hold($source->name(), self::eventRecord('ev-past', $start));
        $this->importFrom($source);
        $this->assertNotNull($this->broughtEvent($source, 'ev-past')->published_at, 'An event over is brought published all the same.');
        $kept = $this->stored(ImportedDocument::class)->where('plugin_id', $source->recordId)->where('type', 'events')->where('source_reference', 'ev-past')->sole();
        $this->assertTrue($kept->brought);
        $this->held->forgetRequests($source->name());

        $this->importFrom($source);

        $this->assertSame([], $this->fullEventReads($source), 'It is not read in full again.');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-past', $start->addHour()));
        $this->held->forgetRequests($source->name());

        $this->importFrom($source);

        $this->assertSame([['ev-past']], array_map(static fn (ImportRequest $request): ?array => $request->onlyRecords, $this->fullEventReads($source)), 'Its end moved, so it is read in full again.');
    }

    public function test_a_run_past_its_share_leaves_events_still_to_bring_and_the_next_run_brings_them(): void
    {
        $source = $this->eventSource();
        $this->settings->set(ImportSettings::RUN_SECONDS, ImportSettings::LEAST_RUN_SECONDS);
        // One read in full takes more than the run's share, and the guard lets a call take that long.
        $this->settings->set(IntegrationSettings::CALL_SECONDS, self::SLOW_SECONDS + 1);
        $records = [];
        for ($n = 1; $n <= self::ENDED_EVENTS; $n++) {
            $records[] = self::eventRecord("ev-{$n}", $this->moment(-40 + $n));
        }
        $this->held->hold($source->name(), ...$records);
        $this->held->slowFullReads($source->name(), self::SLOW_SECONDS);

        $first = $this->importFrom($source);

        $left = self::ENDED_EVENTS - ImportEngine::FULL_READ_EVENTS;
        $this->assertSame(ImportEngine::FULL_READ_EVENTS, $first->madeCount, 'One group is read, the newest first.');
        $this->assertContains([ImportComparison::EVENTS_TO_BRING, $left, 0], $this->comparison($first), 'What waits is counted, never listed.');
        $this->assertNotNull($this->links()->where('plugin_id', $source->recordId)->where('source_reference', 'ev-'.self::ENDED_EVENTS)->first());
        $this->assertNull($this->links()->where('plugin_id', $source->recordId)->where('source_reference', 'ev-1')->first());

        $second = $this->importFrom($source);

        $this->assertSame($left, $second->madeCount);
        $this->assertContains([ImportComparison::EVENTS_TO_BRING, 0, 0], $this->comparison($second));
        $this->assertContains(['events', self::ENDED_EVENTS, self::ENDED_EVENTS], $this->comparison($second));
    }

    public function test_each_run_that_reads_one_group_brings_events_not_brought_before_and_then_reads_the_soonest_linked(): void
    {
        $source = $this->eventSource();
        $this->settings->set(ImportSettings::RUN_SECONDS, ImportSettings::LEAST_RUN_SECONDS);
        $this->settings->set(IntegrationSettings::CALL_SECONDS, self::SLOW_SECONDS + 1);
        $records = [];
        for ($n = 1; $n <= self::COMING_GROUPS * ImportEngine::FULL_READ_EVENTS; $n++) {
            $records[] = self::eventRecord("ev-{$n}", $this->moment($n));
        }
        $this->held->hold($source->name(), ...$records);
        $this->held->slowFullReads($source->name(), self::SLOW_SECONDS);
        $groups = [];

        for ($run = 0; $run <= self::COMING_GROUPS; $run++) {
            $this->held->forgetRequests($source->name());
            $this->importFrom($source);
            $groups[] = array_merge(...array_map(static fn (ImportRequest $request): array => $request->onlyRecords ?? [], $this->fullEventReads($source)));
        }

        $soonest = array_map(static fn (int $n): string => "ev-{$n}", range(1, ImportEngine::FULL_READ_EVENTS));
        for ($group = 0; $group < self::COMING_GROUPS; $group++) {
            $this->assertSame(array_map(static fn (int $n): string => 'ev-'.($group * ImportEngine::FULL_READ_EVENTS + $n), range(1, ImportEngine::FULL_READ_EVENTS)), $groups[$group], 'Each run brings the soonest of those not brought yet.');
        }
        $this->assertSame($soonest, $groups[self::COMING_GROUPS], 'With every one brought, a run reads the soonest linked ones again.');
        $this->assertSame(self::COMING_GROUPS * ImportEngine::FULL_READ_EVENTS, $this->links()->where('plugin_id', $source->recordId)->where('type', 'event')->count());
    }

    public function test_events_that_cannot_be_placed_are_read_after_the_others_and_never_hold_them_back(): void
    {
        $source = $this->eventSource();
        $this->settings->set(ImportSettings::RUN_SECONDS, ImportSettings::LEAST_RUN_SECONDS);
        $this->settings->set(IntegrationSettings::CALL_SECONDS, self::SLOW_SECONDS + 1);
        $records = [];
        for ($n = 1; $n <= self::EACH_SORT; $n++) {
            $records[] = self::eventRecord("ev-u{$n}", $this->moment($n), [ImportFields::tagField(0) => null]);
            $records[] = self::eventRecord("ev-p{$n}", $this->moment(self::EACH_SORT + $n));
        }
        $this->held->hold($source->name(), ...$records);
        $this->held->slowFullReads($source->name(), self::SLOW_SECONDS);
        $ids = static fn (string $sort, int $from, int $to): array => array_map(static fn (int $n): string => "ev-{$sort}{$n}", range($from, $to));
        $runs = [];

        for ($run = 0; $run < 3; $run++) {
            $runs[] = $this->runReadingEvents($source);
        }
        $this->held->slowFullReads($source->name(), 0);
        $runs[] = $this->runReadingEvents($source);

        $this->assertSame($ids('u', 1, 25), $runs[0][0]);
        $this->assertSame([...$ids('u', 26, 30), ...$ids('p', 1, 20)], $runs[1][0], 'Those not tried yet come before those a run could not place.');
        $this->assertSame([...$ids('p', 21, 30), ...$ids('p', 1, 15)], $runs[2][0], 'Those a run could not place come after the linked ones.');
        $this->assertSame(self::EACH_SORT, $this->links()->where('plugin_id', $source->recordId)->where('type', 'event')->count(), 'Every one that can be placed is brought within three runs.');
        $this->assertSame([...$ids('p', 1, 30), ...$ids('u', 1, 30)], $runs[3][0], 'Those that cannot be placed are tried again, after the others.');
        $this->assertSame([$ids('u', 1, 25), $ids('u', 26, 30), [], $ids('u', 1, 30)], array_map(static fn (array $one): array => $one[1], $runs), 'Each is listed not placed whenever it is read.');
        $this->assertSame(['It has no tag, and an event here names at least one category.'], array_values(array_unique(array_map(static fn (UnplacedEntry $entry): string => $entry->reason, $this->notPlacedOf($runs[3][2])))));
    }

    public function test_a_run_that_changes_who_can_come_keeps_the_age_lines_set_here(): void
    {
        $source = $this->eventSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start));
        $this->importFrom($source);
        $event = $this->broughtEvent($source, 'ev-1');
        $set = $this->app->make(EventBook::class)->change($event, new EventInput(['whoCanCome'], audience: EventAudience::Everyone, ageLines: [['fromAge' => 16, 'line' => AgeLine::WithGuardian]]));
        $this->assertInstanceOf(Event::class, $set);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, [ImportFields::AUDIENCE => ImportFields::AUDIENCE_MEMBERS]));

        $run = $this->importFrom($source);

        $this->assertSame(1, $run->changedCount);
        $after = $this->broughtEvent($source, 'ev-1');
        $this->assertSame(EventAudience::Members, $after->audience);
        $lines = $this->stored(EventAgeLine::class)->where('event_id', $after->id)->get()->map(static fn (EventAgeLine $row): array => [$row->from_age, $row->line])->all();
        $this->assertSame([[16, AgeLine::WithGuardian]], $lines);
    }

    public function test_a_dry_run_writes_no_event_and_no_category(): void
    {
        $source = $this->eventSource();
        $tail = $this->tail();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), ['tags.0' => "Dry Topic {$tail}"]));
        $events = $this->rows('events');

        $run = $this->importFrom($source, dryRun: true);

        $this->assertSame(1, $run->madeCount, 'It reports what a real run would make.');
        $this->assertSame($events, $this->rows('events'));
        $this->assertSame(0, $this->stored(EventCategory::class)->where('name', "Dry Topic {$tail}")->count());
        $this->assertSame(0, $this->links()->where('plugin_id', $source->recordId)->count());
    }

    public function test_a_run_announces_nothing_tells_nobody_lists_nothing_and_charges_nobody(): void
    {
        $source = $this->eventSource();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(6), [ImportFields::TITLE => 'Moved and renamed']));
        $tables = ['hook_outbox', 'messages', 'event_listings', 'invoices', 'payments', 'charges'];
        $before = array_map($this->rows(...), $tables);
        $this->held->hold($source->name(), self::eventRecord('ev-2', $this->moment(7)), self::eventRecord('ev-3', $this->moment(8), [ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS]));

        $run = $this->importFrom($source);

        $this->assertSame([2, 1], [$run->madeCount, $run->changedCount]);
        $this->assertSame($before, array_map($this->rows(...), $tables), 'No hook, no message, no listing and no row of the ledger.');
    }

    public function test_an_event_made_here_is_never_touched(): void
    {
        $source = $this->eventSource();
        $tail = $this->tail();
        $category = EventCategories::facts($this->categories()->create("Made Here {$tail}"));
        $start = $this->moment(5);
        $here = $this->app->make(EventFixture::class)->event('Sample Event ev-1', [$category], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The sample hall'), $start, ['registration' => EventRegistration::None]);
        $before = $here->refresh()->getAttributes();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start));

        $this->importFrom($source);

        $this->assertSame($before, $here->refresh()->getAttributes());
        $this->assertNotSame($here->id, $this->broughtEvent($source, 'ev-1')->id, 'The source\'s event is made beside it.');
    }

    public function test_only_an_import_run_brings_an_event(): void
    {
        $this->expectException(\LogicException::class);

        $this->app->make(EventBook::class)->bring(new EventInput(['title'], title: 'Sample Event'), new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The sample hall'), [new MeetingInput(null, $this->moment(3), $this->moment(3)->addHour())], true);
    }

    public function test_the_migration_runs_again_and_holds_an_events_link_to_its_event(): void
    {
        $source = $this->eventSource();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5)));
        $this->importFrom($source);
        $link = $this->links()->where('plugin_id', $source->recordId)->where('source_reference', 'ev-1')->sole();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration): void {
                $migration->up();
                $migration->up();
            });
            $this->assertSame(ImportLinkType::Event, $link->type);
            $this->app->make(MigrationWindow::class)->during(static function () use ($link): void {
                DB::table('import_links')->where('id', $link->id)->update(['event_id' => null]);
            });
            $this->fail('The check holds an event\'s link to its event.');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('import_links_one_local_record', $refused->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_while_a_link_cannot_name_an_event_a_run_reads_none(): void
    {
        $source = $this->eventSource();
        $this->held->hold($source->name(), self::personRecord('pe-1', 'Sample Person'), self::eventRecord('ev-1', $this->moment(5)));
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE import_links DROP COLUMN event_id');
            });

            $run = $this->importFrom($source);

            $this->assertSame(ImportRunState::Finished, $run->state);
            $this->assertSame(1, $run->madeCount, 'The person is placed.');
            $this->assertSame([], $this->eventRequests($source), 'No event is read.');
        } finally {
            DB::rollBack();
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
     * An event as a source holds it in full: for everyone, both prices, a seat limit, a tag of its own,
     * and weekly meetings of two hours from its start.
     *
     * @param  string  $outsideId  The source's id.
     * @param  CarbonImmutable  $start  Its first meeting's start.
     * @param  array<string, string|int|null>  $more  Fields that replace or add to these.
     * @param  int  $meetings  How many meetings it has.
     */
    private static function eventRecord(string $outsideId, CarbonImmutable $start, array $more = [], int $meetings = 1): ImportedRecord
    {
        $fields = [
            ImportFields::TITLE => "Sample Event {$outsideId}",
            ImportFields::DESCRIPTION => 'A sample description.',
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => 1500,
            ImportFields::NONMEMBER_PRICE => 2500,
            ImportFields::SEAT_LIMIT => 12,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addDays(7 * ($meetings - 1))->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => 'Imported Topic',
        ];
        for ($index = 0; $index < $meetings; $index++) {
            $fields[ImportFields::meetingField($index, ImportFields::STARTS_AT)] = $start->addDays(7 * $index)->format(\DateTimeInterface::ATOM);
            $fields[ImportFields::meetingField($index, ImportFields::ENDS_AT)] = $start->addDays(7 * $index)->addHours(2)->format(\DateTimeInterface::ATOM);
        }

        return new ImportedRecord(ImportType::Events, $outsideId, array_filter([...$fields, ...$more], static fn (string|int|null $value): bool => $value !== null));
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
     * The event a source's record was brought as.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $outsideId  The source's id for it.
     */
    private function broughtEvent(InstalledPlugin $source, string $outsideId): Event
    {
        $link = $this->links()->where('plugin_id', $source->recordId)->where('type', 'event')->where('source_reference', $outsideId)->sole();

        return $this->stored(Event::class)->whereKey($link->event_id)->sole();
    }

    /**
     * A query over the import's links.
     *
     * @return Builder<ImportLink>
     */
    private function links(): Builder
    {
        return $this->stored(ImportLink::class);
    }

    /**
     * The categories.
     */
    private function categories(): EventCategories
    {
        return $this->app->make(EventCategories::class);
    }

    /**
     * The names of an event's categories, in order.
     *
     * @param  Event  $event  The event.
     * @return list<string>
     */
    private function categoryNames(Event $event): array
    {
        return array_values(array_map(strval(...), $this->stored(EventCategory::class)->whereIn('id', $this->stored(EventCategoryLink::class)->where('event_id', $event->id)->select('event_category_id'))->orderBy('name')->pluck('name')->all()));
    }

    /**
     * An event's meetings, each its start and end as moments, in order.
     *
     * @param  Event  $event  The event.
     * @return list<array{0: int, 1: int}>
     */
    private function meetingsOf(Event $event): array
    {
        return array_map(static fn (array $row): array => [$row[1], $row[2]], $this->meetingRows($event));
    }

    /**
     * An event's meetings, each its row key, start and end, in order.
     *
     * @param  Event  $event  The event.
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private function meetingRows(Event $event): array
    {
        return array_values($this->stored(EventMeeting::class)->where('event_id', $event->id)->orderBy('starts_at')->get()
            ->map(static fn (EventMeeting $meeting): array => [$meeting->id, $meeting->starts_at->getTimestamp(), $meeting->ends_at->getTimestamp()])->all());
    }

    /**
     * Every request of events a source was asked.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return list<ImportRequest>
     */
    private function eventRequests(InstalledPlugin $source): array
    {
        return array_values(array_map(static fn (array $one): ImportRequest => $one[0], array_filter($this->held->requestsOf($source->name()), static fn (array $one): bool => $one[0]->type === ImportType::Events)));
    }

    /**
     * Run an import, with the source's ids of the events it read in full, in order, and of those it listed
     * not placed.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return array{0: list<string>, 1: list<string>, 2: ImportRunRecord}
     */
    private function runReadingEvents(InstalledPlugin $source): array
    {
        $this->held->forgetRequests($source->name());
        $run = $this->importFrom($source);
        $read = array_merge(...array_map(static fn (ImportRequest $request): array => $request->onlyRecords ?? [], $this->fullEventReads($source)));
        $unplaced = array_values(array_map(static fn (UnplacedEntry $entry): string => $entry->sourceReference, array_filter($this->notPlacedOf($run), static fn (UnplacedEntry $entry): bool => $entry->type === 'events')));

        return [$read, $unplaced, $run];
    }

    /**
     * Every request of events in full a source was asked.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return list<ImportRequest>
     */
    private function fullEventReads(InstalledPlugin $source): array
    {
        return array_values(array_filter($this->eventRequests($source), static fn (ImportRequest $request): bool => ! $request->outline));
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
