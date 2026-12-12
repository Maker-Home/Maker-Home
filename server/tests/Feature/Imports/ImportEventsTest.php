<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Events\CourseRepository;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\ClassRequests\ClassRequestEnd;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\ImportType;
use App\Models\Certifications\CertificationHolding;
use App\Models\ClassRequests\ClassRequest;
use App\Models\Courses\Course;
use App\Models\EventCategories\EventCategory;
use App\Models\Events\Event;
use App\Models\Events\EventAgeLine;
use App\Models\Events\EventCategoryLink;
use App\Models\Events\EventMeeting;
use App\Models\Events\EventPicture;
use App\Models\Imports\ImportedDocument;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\MigrationWindow;
use App\Services\ClassRequests\ClassRequests;
use App\Services\Courses\CourseInstructors;
use App\Services\EventCategories\EventCategories;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepository;
use App\Services\Imports\EventImport;
use App\Services\Imports\ImportComparison;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportLinkColumns;
use App\Services\Imports\ImportLinks;
use App\Services\Permissions\PermissionFunction;
use App\Support\ClassRequests\ClassRequestAsk;
use App\Support\Courses\NewCourse;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\EventFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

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
 * brings an event; and while a link cannot name an event, no event is read. The events of these tests carry
 * a tag that marks a general event, but where a test says otherwise.
 *
 * An event that carries no tag marking a general event, whose whole title matches one course, in any case
 * and punctuation, is made a published class of it, taught by its hosts on the course's list, with nothing
 * of its own, a class over published as any class of the past, one the source shows to its admins alone a
 * draft, and each price and seat limit that differs from the course's listed; one that matches more than one
 * course a person made, or whose title only holds a course's name, is a general event, listed with the
 * courses and counted on every run but once changed here, and stays one when a later run finds a match; one
 * that carries a tag marking a general event is one whatever its title, counted by the tag, and one with no
 * tag is in the category the setting names, counted too; a host not linked is listed; an event changed or canceled here, even while the run reads it, is left and
 * counted refused, an instructor merged here is no change and one removed here is, while a
 * run after nothing changed here writes it as before; a class's host reads its roster and is given nothing
 * else, and nobody is told; a class a run publishes tells each person waiting on its course once, as a class
 * published here does, with the request's own hook, several classes of it in one run once, a dry run nobody, a later run of it nobody again, and a class over or a draft nobody; and while the
 * digest cannot be kept, a run brings every linked event up to date.
 */
final class ImportEventsTest extends ImportsTestCase
{
    /** The migration that keeps the digest of what the import last wrote on an event, by its file. */
    private const string DIGEST_MIGRATION = 'database/migrations/2026_11_19_714101_keep_what_the_import_last_wrote_on_an_event.php';

    /** The tag every event of the tests carries unless it says otherwise. */
    private const string TOPIC = 'Imported Topic';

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
        $tail = $this->tail();
        $source = $this->eventSource(["Workshops {$tail}"]);
        $start = $this->moment(10);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, ['tags.0' => "Workshops {$tail}", 'tags.1' => "Evenings {$tail}"], 2));

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $event = $this->broughtEvent($source, 'ev-1');
        $this->assertNull($event->course_id, 'A general event.');
        $this->assertNotNull($event->published_at);
        $this->assertSame(['Sample Event ev-1', 'A sample description.', EventPlaceType::Elsewhere, 'The sample hall', null], [$event->title, $event->description, $event->place_type, $event->place_words, $this->firstAreaKey($event)]);
        $this->assertSame([EventAudience::Everyone, EventRegistration::Here, 12, 1500, 2500], [$event->audience, $event->registration, $event->seat_limit, ...$this->levelPrices($event)]);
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
        $tail = $this->tail();
        $source = $this->eventSource(["Brand New {$tail}"]);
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
        $tail = $this->tail();
        $source = $this->eventSource(["Old Topic {$tail}"]);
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
        $this->markGeneralEventTags($source, [self::TOPIC]);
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
        $this->assertSame([EventRegistration::Here, 1500, 2500], [$both->registration, ...$this->levelPrices($both)]);
        $this->assertSame([EventRegistration::Here, 1500, null], [$member->registration, ...$this->levelPrices($member)], 'A price not given is not offered.');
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
        $this->assertSame([], $this->differencesOf($second), 'Nothing is listed.');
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
        $set = $this->app->make(EventRepository::class)->change($event, new EventInput(['whoCanCome'], audience: EventAudience::Everyone, ageLines: [['fromAge' => 16, 'line' => AgeLine::WithGuardian]]));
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
        $tail = $this->tail();
        $source = $this->eventSource(["Dry Topic {$tail}"]);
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
        $category = EventCategories::getDetails($this->categories()->create("Made Here {$tail}"));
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

        $this->app->make(EventRepository::class)->bring(new EventInput(['title'], title: 'Sample Event'), new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The sample hall'), [new MeetingInput(null, $this->moment(3), $this->moment(3)->addHour())], true);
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

    public function test_an_event_whose_whole_title_matches_one_course_in_another_case_and_punctuation_is_made_a_published_class_taught_by_its_host_with_nothing_of_its_own(): void
    {
        $source = $this->classSource();
        $course = $this->course();
        [$host, $reference] = $this->host($source, $course);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => str_replace(' ', '-', mb_strtoupper($course->name)).'!', ImportFields::instructorField(0) => $reference]));

        $run = $this->importFrom($source);

        $event = $this->broughtEvent($source, 'ev-1');
        $this->assertSame([$course->id, null, null, null], [$event->course_id, $event->title, $event->description, $event->note], 'A class of the course, with no text of its own.');
        $this->assertNotNull($event->published_at);
        $this->assertFalse($this->stored(EventPicture::class)->where('event_id', $event->id)->exists(), 'No picture of its own.');
        $rules = $this->app->make(EventRepository::class)->rulesOf($event);
        $this->assertSame([$course->name, 1500, 2500, 12], [$rules->title, $rules->first()->memberPrice?->amount, $rules->first()->nonmemberPrice?->amount, $rules->seats], 'Its course\'s name, prices and seats.');
        $this->assertSame([$host->id], $this->instructorKeys($event));
        $this->assertSame([], $this->categoryNames($event), 'The tags bring no category.');
        $this->assertSame([], $this->eventDifferencesOf($run));
        $this->assertSame(1, $run->madeCount);
    }

    public function test_a_matched_event_that_is_over_is_made_a_published_class_with_its_instructors_as_any_class_of_the_past_and_nobody_is_told(): void
    {
        $source = $this->classSource();
        $course = $this->course();
        [$host, $reference] = $this->host($source, $course);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(-10), [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $reference]));
        $request = $this->waitingOn($course);
        $tables = ['hook_outbox', 'jobs', 'messages', 'event_listings'];
        $before = array_map($this->rows(...), $tables);

        $run = $this->importFrom($source);

        $event = $this->broughtEvent($source, 'ev-1');
        $repository = $this->app->make(EventRepository::class);
        $this->assertSame([$course->id, EventState::Published, [$host->id]], [$event->course_id, $event->state(), $this->instructorKeys($event)]);
        $this->assertTrue($repository->isOver($repository->meetingsOf([$event])[$event->id]), 'A published class of the past, as any class over is.');
        $this->assertSame([], $this->eventDifferencesOf($run));
        $this->assertSame($before, array_map($this->rows(...), $tables), 'No hook, no notice queued for the instructor named or for the person waiting on its course, no message and no listing.');
        $this->assertNull($request->refresh()->ended_at, 'A class over when it arrives ends no request.');
    }

    public function test_several_classes_of_one_course_in_one_run_tell_each_person_waiting_once_with_the_requests_own_hook(): void
    {
        $source = $this->classSource();
        $course = $this->course();
        [, $host] = $this->host($source, $course);
        $waiting = [$this->waitingOn($course), $this->waitingOn($course)];
        $this->held->hold(
            $source->name(),
            self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $host]),
            self::eventRecord('ev-2', $this->moment(7), [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $host]),
        );

        $this->importFrom($source);

        $classes = [$this->broughtEvent($source, 'ev-1')->id, $this->broughtEvent($source, 'ev-2')->id];
        foreach ($waiting as $request) {
            $this->assertSame(1, $this->scheduledNotices($request), 'Each person waiting is told once, however many classes of the course arrive.');
            $this->assertSame(ClassRequestEnd::Scheduled, $request->refresh()->ended_as);
            $this->assertContains($request->event_id, $classes);
            $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::ClassRequestScheduled->value)->where('ids->classRequestId', $request->public_id)->count(), 'The request\'s end announces its hook, as a class published here does.');
        }
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::EventPublished->value)->whereIn('ids->eventId', [$this->broughtEvent($source, 'ev-1')->public_id, $this->broughtEvent($source, 'ev-2')->public_id])->count(), 'The classes brought are not announced.');
    }

    public function test_a_dry_run_tells_nobody_waiting_and_ends_no_request(): void
    {
        $source = $this->classSource();
        $course = $this->course();
        [, $host] = $this->host($source, $course);
        $request = $this->waitingOn($course);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $host]));

        $this->importFrom($source, dryRun: true);

        $this->assertSame(0, $this->scheduledNotices($request));
        $this->assertNull($request->refresh()->ended_at);
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::ClassRequestScheduled->value)->where('ids->classRequestId', $request->public_id)->count());
    }

    public function test_classes_a_run_brings_tell_each_person_waiting_on_their_course_once_and_a_later_run_tells_nobody_again(): void
    {
        $source = $this->classSource();
        [$first, $second] = [$this->course(), $this->course()];
        [, $firstHost] = $this->host($source, $first);
        [, $secondHost] = $this->host($source, $second);
        $waiting = [$this->waitingOn($first), $this->waitingOn($first), $this->waitingOn($second)];
        $records = [
            self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $first->name, ImportFields::instructorField(0) => $firstHost]),
            self::eventRecord('ev-2', $this->moment(6), [ImportFields::TITLE => $second->name, ImportFields::instructorField(0) => $secondHost]),
        ];
        $this->held->hold($source->name(), ...$records);

        $this->importFrom($source);

        $classes = [$this->broughtEvent($source, 'ev-1'), $this->broughtEvent($source, 'ev-2')];
        foreach ($waiting as $index => $request) {
            $this->assertSame(1, $this->scheduledNotices($request), 'Each person waiting is told once.');
            $this->assertSame([ClassRequestEnd::Scheduled, $classes[$index < 2 ? 0 : 1]->id], [$request->refresh()->ended_as, $request->event_id], 'Told of the class of their own course.');
        }
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$records);
        $this->importFrom($source);
        foreach ($waiting as $request) {
            $this->assertSame(1, $this->scheduledNotices($request), 'A later run of the same class tells nobody again.');
        }
    }

    public function test_a_class_brought_as_a_draft_tells_nobody_until_a_later_run_publishes_it(): void
    {
        $source = $this->classSource();
        $course = $this->course();
        [, $reference] = $this->host($source, $course);
        $request = $this->waitingOn($course);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, [ImportFields::TITLE => $course->name, ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ImportFields::instructorField(0) => $reference]));
        $this->importFrom($source);
        $this->assertSame(0, $this->scheduledNotices($request));
        $this->assertNull($request->refresh()->ended_at);

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $reference]));
        $this->importFrom($source);

        $this->assertSame(EventState::Published, $this->broughtEvent($source, 'ev-1')->state());
        $this->assertSame(1, $this->scheduledNotices($request), 'Published by a later run, the class tells the person waiting.');
    }

    public function test_a_matched_event_the_source_shows_to_its_admins_alone_is_made_a_draft_class_with_its_instructors(): void
    {
        $source = $this->classSource();
        $course = $this->course();
        [$host, $reference] = $this->host($source, $course);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $course->name, ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ImportFields::instructorField(0) => $reference]));

        $this->importFrom($source);

        $event = $this->broughtEvent($source, 'ev-1');
        $this->assertSame([$course->id, EventState::Draft, [$host->id]], [$event->course_id, $event->state(), $this->instructorKeys($event)]);
    }

    public function test_a_class_whose_source_differs_from_its_course_in_prices_and_seats_is_brought_and_each_difference_listed(): void
    {
        $source = $this->classSource();
        $course = $this->course(2000, 3500, 6);
        [, $reference] = $this->host($source, $course);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $reference]));

        $run = $this->importFrom($source);

        $this->assertSame($course->id, $this->broughtEvent($source, 'ev-1')->course_id);
        $shown = fn (int $amount): string => LedgerAmounts::words(new Money($amount, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)));
        $this->assertSame([
            "Its member's price at the source, {$shown(1500)}, is not its course's, {$shown(2000)}. A class's prices are its course's.",
            "Its nonmember's price at the source, {$shown(2500)}, is not its course's, {$shown(3500)}. A class's prices are its course's.",
            "Its seat limit at the source, 12, is not its course's, 6. A class's seats are its course's.",
        ], array_column($this->eventDifferencesOf($run), 2));
    }

    public function test_an_event_matching_more_than_one_course_a_person_made_is_made_a_general_event_listed_and_counted(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $courses = $this->app->make(CourseFixture::class);
        foreach (["Router Basics {$tail}", "Router-Basics {$tail}"] as $name) {
            $courses->course(new NewCourse($name, 'A sample course.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, []));
        }
        $this->held->hold($source->name(), self::eventRecord('ev-two', $this->moment(6), [ImportFields::TITLE => "router basics {$tail}"]));

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtEvent($source, 'ev-two')->course_id);
        $this->assertSame([['events', 'ev-two', "It matches more than one course: Router Basics {$tail}, Router-Basics {$tail}.", null]], $this->differencesOf($run));
        $comparison = $this->comparison($run);
        $this->assertContains([ImportComparison::EVENTS_MATCHING_MANY_COURSES, 1, 0], $comparison);
        $this->assertContains([ImportComparison::COURSES_MADE, 0, 0], $comparison);
    }

    public function test_an_event_whose_title_only_holds_a_courses_name_is_made_a_general_event_listed_with_the_courses_and_counted(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $courses = $this->app->make(CourseFixture::class);
        foreach (["Intro to Brazing {$tail}", "Shop Safety {$tail}"] as $name) {
            $courses->course(new NewCourse($name, 'A sample course.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, []));
        }
        $this->held->hold(
            $source->name(),
            self::eventRecord('ev-session', $this->moment(5), [ImportFields::TITLE => "Intro to Brazing {$tail} - Evening"]),
            self::eventRecord('ev-advanced', $this->moment(6), [ImportFields::TITLE => "Advanced Joining (Prerequisite: Intro to Brazing {$tail})"]),
            self::eventRecord('ev-both', $this->moment(7), [ImportFields::TITLE => "Intro to Brazing {$tail} | Shop Safety {$tail}"]),
        );

        $run = $this->importFrom($source);

        foreach (['ev-session', 'ev-advanced', 'ev-both'] as $externalId) {
            $this->assertNull($this->broughtEvent($source, $externalId)->course_id, "{$externalId} is a general event.");
        }
        $this->assertSame([
            ['events', 'ev-session', "Its title holds the name of Intro to Brazing {$tail}; it was left a general event.", null],
            ['events', 'ev-advanced', "Its title holds the name of Intro to Brazing {$tail}; it was left a general event.", null],
            ['events', 'ev-both', "Its title holds the names of Intro to Brazing {$tail}, Shop Safety {$tail}; it was left a general event.", null],
        ], $this->differencesOf($run));
        $comparison = $this->comparison($run);
        $this->assertContains([ImportComparison::EVENTS_HOLDING_A_COURSE_NAME, 3, 0], $comparison);
        $this->assertContains([ImportComparison::COURSES_MADE, 0, 0], $comparison);
    }

    public function test_a_second_run_with_nothing_changed_lists_and_counts_the_unmatched_events_again_but_not_one_changed_here(): void
    {
        $source = $this->eventSource(['Social']);
        $tail = $this->tail();
        foreach (["Router Basics {$tail}", "Router-Basics {$tail}", "Lathe Basics {$tail}"] as $name) {
            $this->app->make(CourseFixture::class)->course(new NewCourse($name, 'A sample course.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, []));
        }
        $this->held->hold(
            $source->name(),
            self::eventRecord('ev-two', $this->moment(6), [ImportFields::TITLE => "Router Basics {$tail}"]),
            self::eventRecord('ev-part', $this->moment(7), [ImportFields::TITLE => "Lathe Basics {$tail}: Evening"]),
            self::eventRecord('ev-changed', $this->moment(8), [ImportFields::TITLE => "Social Night {$tail}", ImportFields::tagField(0) => 'social']),
        );
        $first = $this->importFrom($source);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->change($this->broughtEvent($source, 'ev-changed'), new EventInput(['description'], description: 'Written here.')));

        $second = $this->importFrom($source);

        $listed = [
            ['events', 'ev-two', "It matches more than one course: Router Basics {$tail}, Router-Basics {$tail}.", null],
            ['events', 'ev-part', "Its title holds the name of Lathe Basics {$tail}; it was left a general event.", null],
        ];
        $this->assertSame($listed, $this->differencesOf($first), 'An event that a tag marks a general event matches nothing to list.');
        $this->assertContains([ImportComparison::generalEventsTagged('Social'), 1, 0], $this->comparison($first), 'Counted by the tag as the setting has it.');
        $this->assertSame([['events', 'ev-changed', EventImport::CHANGED_HERE, null], ...$listed], $this->differencesOf($second), 'The same again, and nothing of the event changed here but that it is left.');
        $this->assertSame([0, 2, 1], [$second->changedCount, $second->unchangedCount, $second->refusedCount]);
        $comparison = $this->comparison($second);
        foreach ([ImportComparison::EVENTS_MATCHING_MANY_COURSES, ImportComparison::EVENTS_HOLDING_A_COURSE_NAME] as $measure) {
            $this->assertContains([$measure, 1, 0], $comparison);
        }
        $this->assertNotContains(ImportComparison::generalEventsTagged('Social'), array_column($comparison, 0), 'An event changed here is not counted.');
    }

    public function test_an_event_with_a_tag_marking_a_general_event_is_one_whatever_its_title_and_one_with_no_tag_is_in_the_named_category(): void
    {
        $source = $this->eventSource(['Social Hour']);
        $course = $this->course();
        $category = $this->categories()->create('Gatherings '.$this->tail());
        $this->settings->set(ImportSettings::UNTAGGED_EVENT_CATEGORY, [$source->name() => $category->public_id]);
        $noTag = self::eventRecord('ev-no-tag', $this->moment(6));
        $noTag = new ImportedRecord(ImportType::Events, 'ev-no-tag', array_filter($noTag->fields, static fn (string $name): bool => ! str_starts_with($name, 'tags.'), ARRAY_FILTER_USE_KEY));
        $this->held->hold($source->name(), self::eventRecord('ev-tagged', $this->moment(5), [ImportFields::TITLE => $course->name, ImportFields::tagField(0) => ' social hour ', ImportFields::tagField(1) => 'Laser Cutter']), $noTag);

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtEvent($source, 'ev-tagged')->course_id, 'A tag that marks a general event makes one, though its title is a course\'s.');
        $untagged = $this->broughtEvent($source, 'ev-no-tag');
        $this->assertSame([null, [$category->name]], [$untagged->course_id, $this->categoryNames($untagged)]);
        $comparison = $this->comparison($run);
        $this->assertContains([ImportComparison::generalEventsTagged('Social Hour'), 1, 0], $comparison);
        $this->assertContains([ImportComparison::GENERAL_EVENTS_UNTAGGED, 1, 0], $comparison);
        $this->assertContains([ImportComparison::COURSES_MADE, 0, 0], $comparison);
    }

    public function test_an_event_whose_title_is_listed_is_a_general_event_whatever_its_subject_tag_makes_no_course_and_is_counted_by_its_title(): void
    {
        $source = $this->classSource();
        $title = 'Repair Cafe '.$this->tail();
        $this->settings->set(ImportSettings::GENERAL_EVENT_TITLES, [$source->name() => [mb_strtoupper($title).'!']]);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::tagField(0) => 'Electronics']));

        $first = $this->importFrom($source);

        $this->assertNull($this->broughtEvent($source, 'ev-1')->course_id, 'A general event.');
        $this->assertSame(0, $this->links()->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Course->value)->count(), 'No course is made.');
        $this->assertContains([ImportComparison::COURSES_MADE, 0, 0], $this->comparison($first));

        $second = $this->importFrom($source);

        $this->assertContains([ImportComparison::GENERAL_EVENTS_BY_TITLE, 1, 0], $this->comparison($second), 'Counted by its title, on a run that finds it linked.');
    }

    public function test_a_general_event_that_a_later_run_finds_matching_a_course_stays_general_and_is_listed(): void
    {
        $source = $this->eventSource();
        $tail = $this->tail();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => "Lathe Basics {$tail}"]));
        $this->importFrom($source);
        $this->app->make(CourseFixture::class)->course(new NewCourse("Lathe Basics {$tail}", 'A sample course.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, []));

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtEvent($source, 'ev-1')->course_id);
        $this->assertSame([['events', 'ev-1', "It now matches the course Lathe Basics {$tail}. An event brought as a general event stays one.", null]], $this->differencesOf($run));
    }

    public function test_a_host_not_linked_to_a_person_here_is_listed_and_the_others_named(): void
    {
        $source = $this->eventSource();
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::instructorField(0) => 'pe-nobody', ImportFields::instructorField(1) => $reference]));

        $run = $this->importFrom($source);

        $this->assertSame([$host->id], $this->instructorKeys($this->broughtEvent($source, 'ev-1')));
        $this->assertContains(['events', 'ev-1', 'Its host pe-nobody is not a person here yet, so they are not named an instructor.', null], $this->differencesOf($run));
    }

    public function test_an_event_changed_here_and_one_canceled_here_are_left_and_counted_refused(): void
    {
        $source = $this->eventSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-changed', $start), self::eventRecord('ev-canceled', $start));
        $this->importFrom($source);
        $repository = $this->app->make(EventRepository::class);
        $this->assertInstanceOf(Event::class, $repository->change($this->broughtEvent($source, 'ev-changed'), new EventInput(['title'], title: 'Renamed here')));
        $this->assertInstanceOf(Event::class, $repository->cancel($this->broughtEvent($source, 'ev-canceled'), 'Canceled here.'));
        $before = [$this->broughtEvent($source, 'ev-changed')->getAttributes(), $this->broughtEvent($source, 'ev-canceled')->getAttributes()];
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-changed', $start->addDay(), [ImportFields::TITLE => 'Renamed at the source']), self::eventRecord('ev-canceled', $start->addDay()));

        $run = $this->importFrom($source);

        $this->assertSame($before, [$this->broughtEvent($source, 'ev-changed')->getAttributes(), $this->broughtEvent($source, 'ev-canceled')->getAttributes()], 'Nothing of either is written.');
        $this->assertSame([2, 0], [$run->refusedCount, $run->changedCount]);
        $this->assertSame([['events', 'ev-changed', EventImport::CHANGED_HERE, null], ['events', 'ev-canceled', EventImport::CHANGED_HERE, null]], $this->differencesOf($run));
    }

    public function test_a_change_saved_here_while_the_run_reads_an_event_is_left_and_counted_refused(): void
    {
        $source = $this->classSource();
        $course = $this->course();
        [, $reference] = $this->host($source, $course);
        [$other] = $this->host($source, $course);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $reference]));
        $this->importFrom($source);
        $class = $this->broughtEvent($source, 'ev-1');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start->addDay(), [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $reference]));
        // The class's course is read after the run has read the event and before it writes: the admin saves another instructor there.
        $repository = $this->app->make(CourseRepository::class);
        $instructors = $this->app->make(EventInstructors::class);
        $saved = false;
        $this->swap(CourseRepository::class, new readonly class($repository, static function () use (&$saved, $instructors, $class, $other): void {
            if (! $saved) {
                $saved = true;
                Assert::assertTrue($instructors->set($class, [$other]));
            }
        }, $course->id) implements CourseRepository {

            /**
             * @param  CourseRepository  $repository  The courses.
             * @param  \Closure(): void  $between  What an admin saves when the class's course is read by its key.
             * @param  int  $courseKey  The class's course.
             */
            public function __construct(private CourseRepository $repository, private \Closure $between, private int $courseKey) {}

            /** The course of a public id, as the courses answer it. */
            #[\Override]
            public function find(string $courseId): ?CourseDetails
            {
                return $this->repository->find($courseId);
            }

            /** The courses of some row keys, the admin's change saved first where the class's course alone is asked. */
            #[\Override]
            public function getByKeys(array $keys): array
            {
                if ($keys === [$this->courseKey]) {
                    ($this->between)();
                }

                return $this->repository->getByKeys($keys);
            }

            /** The names of the courses in use, as the courses answer them. */
            #[\Override]
            public function listNamesInUse(): array
            {
                return $this->repository->listNamesInUse();
            }
        });

        $run = $this->importFrom($source);

        $this->assertTrue($saved);
        $this->assertSame([$other->id], $this->instructorKeys($class), 'What the admin saved stands.');
        $this->assertSame([$start->getTimestamp()], array_column($this->meetingsOf($class), 0), 'The move at the source is not written.');
        $this->assertSame([1, 0], [$run->refusedCount, $run->changedCount]);
        $this->assertSame([['events', 'ev-1', EventImport::CHANGED_HERE, null]], $this->eventDifferencesOf($run));
    }

    public function test_an_instructor_merged_here_is_no_change_here_and_a_move_is_applied_while_one_removed_here_is(): void
    {
        $source = $this->eventSource();
        $merged = $this->people->person();
        $first = 'pe-host-'.$this->tail();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($source->recordId ?? throw new \LogicException('A source installed is on record.'), ImportLinkType::Person, $first, $merged->id));
        [, $second] = $this->host($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-merged', $start, [ImportFields::instructorField(0) => $first]), self::eventRecord('ev-removed', $start, [ImportFields::instructorField(0) => $second]));
        $this->importFrom($source);
        $kept = $this->people->person();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $this->assertTrue($this->app->make(EventInstructors::class)->set($this->broughtEvent($source, 'ev-removed'), []));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-merged', $start->addDay(), [ImportFields::instructorField(0) => $first]), self::eventRecord('ev-removed', $start->addDay(), [ImportFields::instructorField(0) => $second]));

        $run = $this->importFrom($source);

        $moved = $this->broughtEvent($source, 'ev-merged');
        $this->assertSame([$start->addDay()->getTimestamp()], array_column($this->meetingsOf($moved), 0), 'The move at the source is applied.');
        $this->assertSame([$kept->id], $this->instructorKeys($moved));
        $removed = $this->broughtEvent($source, 'ev-removed');
        $this->assertSame([[$start->getTimestamp()], []], [array_column($this->meetingsOf($removed), 0), $this->instructorKeys($removed)], 'Left as it was changed here.');
        $this->assertSame([1, 1], [$run->changedCount, $run->refusedCount]);
        $this->assertContains(['events', 'ev-removed', EventImport::CHANGED_HERE, null], $this->eventDifferencesOf($run));
        $this->assertNotContains(['events', 'ev-merged', EventImport::CHANGED_HERE, null], $this->eventDifferencesOf($run));
    }

    public function test_a_run_after_nothing_was_changed_here_writes_the_event_as_before_and_a_class_its_new_hosts(): void
    {
        $source = $this->eventSource();
        $course = $this->course();
        [, $first] = $this->host($source, $course);
        [$second, $next] = $this->host($source, $course);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-general', $start), self::eventRecord('ev-class', $start, [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $first, ImportFields::tagField(0) => 'Class Topic']));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-general', $start, [ImportFields::TITLE => 'Renamed at the source']), self::eventRecord('ev-class', $start->addDay(), [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $next, ImportFields::tagField(0) => 'Class Topic']));

        $run = $this->importFrom($source);

        $this->assertSame([2, 0], [$run->changedCount, $run->refusedCount]);
        $this->assertSame('Renamed at the source', $this->broughtEvent($source, 'ev-general')->title);
        $class = $this->broughtEvent($source, 'ev-class');
        $this->assertSame([$second->id], $this->instructorKeys($class), 'Its hosts are set whole.');
        $this->assertSame(EventImport::MOVE_REASON, $class->move_reason);

        $third = $this->importFrom($source);

        $this->assertSame([0, 2, 0], [$third->changedCount, $third->unchangedCount, $third->refusedCount], 'What the import wrote is not a change made here.');
    }

    public function test_the_host_of_an_imported_class_reads_its_roster_and_is_given_nothing_else_and_nobody_is_told(): void
    {
        $source = $this->classSource();
        $course = $this->course();
        [$host, $reference] = $this->host($source, $course);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $course->name, ImportFields::instructorField(0) => $reference]));
        $tables = ['hook_outbox', 'messages', 'jobs', 'event_listings'];
        $before = array_map($this->rows(...), $tables);
        $held = [$this->stored(RoleGrant::class)->where('person_id', $host->id)->count(), $this->stored(CertificationHolding::class)->where('person_id', $host->id)->count()];

        $this->importFrom($source);

        $after = array_map($this->rows(...), $tables);
        $class = $this->broughtEvent($source, 'ev-1');
        $permissions = $this->app->make(PermissionFunction::class);
        $caller = $this->app->make(CallerFixture::class)->caller($host);
        $this->assertTrue($permissions->checkRecord($caller, [Permission::EventsEventRosterView, Permission::EventsEventRosterMineView], $class), 'The roster of the class they teach.');
        foreach ([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate] as $permission) {
            $this->assertNotTrue($permissions->checkRecord($caller, $permission, $class), $permission->value);
        }
        $this->assertSame($held, [$this->stored(RoleGrant::class)->where('person_id', $host->id)->count(), $this->stored(CertificationHolding::class)->where('person_id', $host->id)->count()], 'No role and no certification is given.');
        $this->assertSame($before, $after, 'No hook, no message, no notice queued and no listing.');
    }

    public function test_the_digest_migration_runs_again_and_while_it_is_pending_a_run_overwrites_a_change_made_here(): void
    {
        $source = $this->eventSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start));
        $this->importFrom($source);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->change($this->broughtEvent($source, 'ev-1'), new EventInput(['title'], title: 'Renamed here')));
        DB::beginTransaction();
        try {
            $migration = require base_path(self::DIGEST_MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration): void {
                $migration->up();
                $migration->up();
                DB::statement('ALTER TABLE import_links DROP COLUMN written_digest');
            });
            $this->app->forgetInstance(ImportLinkColumns::class);
            $this->forgetBuiltServices();

            $run = $this->importFrom($source);

            $this->assertSame([1, 0], [$run->changedCount, $run->refusedCount]);
            $this->assertSame('Sample Event ev-1', $this->broughtEvent($source, 'ev-1')->title, 'With no digest kept, the run brings it up to date.');
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(ImportLinkColumns::class);
        }
    }

    /**
     * A source of the test's own that reads people, memberships and events, and gives outlines, with the
     * tags that mark its general events: by default the tag every event of {@see eventRecord()} carries, so
     * its events are general events.
     *
     * @param  list<string>  $generalTags  The tags that mark a general event.
     */
    private function eventSource(array $generalTags = [self::TOPIC]): InstalledPlugin
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        $this->markGeneralEventTags($source, $generalTags);

        return $source;
    }

    /**
     * A source as {@see eventSource()} gives, no tag of which marks a general event, so each event it gives
     * that carries a tag is a class.
     */
    private function classSource(): InstalledPlugin
    {
        return $this->eventSource([]);
    }

    /**
     * An event as a source holds it in full: for everyone, both prices, a seat limit, a tag of its own,
     * and weekly meetings of two hours from its start.
     *
     * @param  string  $externalId  The source's id.
     * @param  CarbonImmutable  $start  Its first meeting's start.
     * @param  array<string, string|int|null>  $more  Fields that replace or add to these.
     * @param  int  $meetings  How many meetings it has.
     */
    private static function eventRecord(string $externalId, CarbonImmutable $start, array $more = [], int $meetings = 1): ImportedRecord
    {
        $fields = [
            ImportFields::TITLE => "Sample Event {$externalId}",
            ImportFields::DESCRIPTION => 'A sample description.',
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => 1500,
            ImportFields::NONMEMBER_PRICE => 2500,
            ImportFields::SEAT_LIMIT => 12,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addDays(7 * ($meetings - 1))->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => self::TOPIC,
        ];
        for ($index = 0; $index < $meetings; $index++) {
            $fields[ImportFields::meetingField($index, ImportFields::STARTS_AT)] = $start->addDays(7 * $index)->format(\DateTimeInterface::ATOM);
            $fields[ImportFields::meetingField($index, ImportFields::ENDS_AT)] = $start->addDays(7 * $index)->addHours(2)->format(\DateTimeInterface::ATOM);
        }

        return new ImportedRecord(ImportType::Events, $externalId, array_filter([...$fields, ...$more], static fn (string|int|null $value): bool => $value !== null));
    }

    /**
     * A course for everyone with both prices, no materials fee and a seat limit.
     *
     * @param  int  $memberPrice  Its member's price, in minor units.
     * @param  int  $nonmemberPrice  Its nonmember's price, in minor units.
     * @param  int  $seats  Its seats.
     */
    private function course(int $memberPrice = 1500, int $nonmemberPrice = 2500, int $seats = 12): Course
    {
        return $this->app->make(CourseFixture::class)->withTwoPrices($memberPrice, $nonmemberPrice, 0, $seats);
    }

    /**
     * A person here who signs in, linked to a source's person, and put on a course's list of instructors
     * where one is given.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  ?Course  $course  The course whose list they are put on; null for none.
     * @return array{0: Person, 1: string} The person, and the source's id for them.
     */
    private function host(InstalledPlugin $source, ?Course $course = null): array
    {
        $person = $this->people->withSignIn();
        $reference = 'pe-host-'.$this->tail();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($source->recordId ?? throw new \LogicException('A source installed is on record.'), ImportLinkType::Person, $reference, $person->id));
        if ($course !== null) {
            $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
        }

        return [$person, $reference];
    }

    /**
     * An open request for a course, asked by a member of its own.
     *
     * @param  Course  $course  The course.
     */
    private function waitingOn(Course $course): ClassRequest
    {
        $asked = $this->app->make(ClassRequests::class)->request($this->people->person(), new ClassRequestAsk($course->public_id, null, null, [], []), null);
        $this->assertInstanceOf(ClassRequest::class, $asked);

        return $asked;
    }

    /**
     * How many notices that a class of its course is scheduled were queued for a request.
     *
     * @param  ClassRequest  $request  The request.
     */
    private function scheduledNotices(ClassRequest $request): int
    {
        return DB::table('jobs')->where('payload', 'like', '%SendClassRequestNotice%')->where('payload', 'like', '%'.$request->public_id.'%')->count();
    }

    /**
     * The differences a run listed of events, each type, reference, reason and person.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<array{0: string, 1: string, 2: string, 3: ?int}>
     */
    private function eventDifferencesOf(ImportRunRecord $run): array
    {
        return array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === 'events'));
    }

    /**
     * The row keys of the people who teach an event, in the order they were named.
     *
     * @param  Event  $event  The event.
     * @return list<int>
     */
    private function instructorKeys(Event $event): array
    {
        return array_map(static fn (Person $person): int => $person->id, $this->app->make(EventInstructors::class)->of([$event])[$event->id] ?? []);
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
     * @param  string  $externalId  The source's id for it.
     */
    private function broughtEvent(InstalledPlugin $source, string $externalId): Event
    {
        $link = $this->links()->where('plugin_id', $source->recordId)->where('type', 'event')->where('source_reference', $externalId)->sole();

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

    /**
     * An event's own first pricing level's member's and nonmember's prices, in minor units.
     *
     * @param  Event  $event  The event.
     * @return list<?int>
     */
    private function levelPrices(Event $event): array
    {
        $level = DB::table('pricing_levels')->where('event_id', $event->id)->whereNull('retired_at')->orderBy('position')->first(['member_price_amount', 'nonmember_price_amount']);

        return [$level?->member_price_amount, $level?->nonmember_price_amount];
    }
}
