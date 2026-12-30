<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Authorizer;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\People\PersonMerger;
use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\SessionRequests\SessionRequestEnd;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionPriceFor;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;
use App\Jobs\Hooks\RunHookListener;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Models\Areas\Area;
use App\Models\Categories\Category;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Imports\ImportedDocument;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramAgeLine;
use App\Models\Programs\ProgramCategory;
use App\Models\Registrations\Registration;
use App\Models\SessionRequests\SessionRequest;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionArea;
use App\Services\Audit\MigrationWindow;
use App\Services\Categories\Categories;
use App\Services\Imports\ImportComparison;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRecordsMadeNotices;
use App\Services\Imports\SessionImport;
use App\Services\Permissions\PermissionFunction;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Registrations\Registrations;
use App\Services\SessionRequests\SessionRequests;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Programs\NewProgram;
use App\Support\Programs\ProgramChange;
use App\Support\PublicId;
use App\Support\SessionRequests\SessionRequestAsk;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTimesInput;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\ProgramFixture;
use Database\Fixtures\SessionFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\Certifications\CarriedPermissions;
use Tests\Support\Roles\GrantsPermissions;

/**
 * The import of a source's events: each a live event of type Event where its tag marks one, and a published
 * session of the program its whole title matches where none does, its hosts here added to a class's list of
 * instructors (MIG-6, MIG-22, MIG-23, EVT-1, EVT-6, EVT-28, EVT-29, CERT-11).
 */
final class ImportSessionsTest extends ImportsTestCase
{
    use CarriedPermissions;
    use GrantsPermissions;

    /** The tag every session of the tests carries unless it says otherwise. */
    private const string TOPIC = 'Imported Topic';

    /** How many ended sessions the large source holds: more than one group of a run's full read. */
    private const int ENDED_EVENTS = 30;

    /** How many groups of a run's full read the sessions still to come fill. */
    private const int COMING_GROUPS = 3;

    /** How many sessions still to come the source gives that can never be placed, and how many that can. */
    private const int EACH_SORT = 30;

    /** How far the clock moves at each read in full of the large source: more than a run's share at once. */
    private const int SLOW_SECONDS = 31;

    /** A word of the test's own that ends each session's title, so a program an earlier test's session made is never this test's. */
    private static string $own = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::$own = bin2hex(random_bytes(4));
    }

    public function test_an_event_is_made_a_published_session_of_a_program_of_type_event_that_registers_here_with_its_place_times_seats_prices_and_categories(): void
    {
        $tail = $this->tail();
        $source = $this->sessionSource(["Workshops {$tail}"]);
        $start = $this->moment(10);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, ['tags.0' => "Workshops {$tail}", 'tags.1' => "Evenings {$tail}"]));

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $session = $this->broughtSession($source, 'ev-1');
        $program = $this->programOf($session);
        $this->assertSame(ProgramType::EventProgram, $program->type, 'A session of a program of type event.');
        $this->assertNotNull($session->published_at);
        $this->assertSame([self::titleOf('ev-1'), 'A sample description.', SessionPlaceType::Elsewhere, 'The sample hall', null], [$program->name, $program->description, $session->place_type, $session->place_words, $this->firstAreaKey($session)]);
        $this->assertSame([null, null], [$session->title, $session->description], 'A session still to come keeps none of its program\'s facts.');
        $this->assertSame([ProgramAudience::Everyone, SessionRegistration::Here, 12, 1500, 2500], [$program->audience, $program->registration, $program->seats, ...$this->levelPrices($session)]);
        $this->assertSame([$start->getTimestamp(), $start->addHours(2)->getTimestamp()], $this->timesOf($session));
        $this->assertSame(["Evenings {$tail}", "Workshops {$tail}"], $this->categoryNames($session));
        $this->assertSame(2, $run->madeCount, 'The session, and the program of type event made for its title.');
        $comparison = $this->comparison($run);
        $this->assertContains(['events', 1, 1], $comparison);
        $this->assertContains(['events here that the source no longer gives', 0, 0], $comparison);
        $this->assertContains([ImportComparison::EVENTS_TO_BRING, 0, 0], $comparison);
    }

    public function test_a_tag_finds_its_category_in_another_case_and_a_new_one_makes_its_category(): void
    {
        $tail = $this->tail();
        $source = $this->sessionSource(["Brand New {$tail}"]);
        $existing = $this->categories()->create("Woodworking {$tail}");
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), ['tags.0' => "  woodworking {$tail}  ", 'tags.1' => "Brand New {$tail}"]));

        $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame(["Brand New {$tail}", "Woodworking {$tail}"], $this->categoryNames($session));
        $this->assertTrue($this->stored(ProgramCategory::class)->where('program_id', $session->program_id)->where('category_id', $existing->id)->exists(), 'The category in use of that name, in another case.');
        $this->assertSame(1, $this->stored(Category::class)->where('name', 'like', "%{$tail}")->where('name', "Brand New {$tail}")->count(), 'One category is made for the new tag.');
    }

    public function test_a_retired_categorys_tag_brings_none_and_an_event_left_with_none_is_not_placed(): void
    {
        $tail = $this->tail();
        $source = $this->sessionSource(["Old Topic {$tail}"]);
        $retired = $this->categories()->retire($this->categories()->create("Old Topic {$tail}"));
        $this->held->hold(
            $source->name(),
            self::sessionRecord('ev-both', $this->moment(5), ['tags.0' => "Old Topic {$tail}", 'tags.1' => "Fresh Topic {$tail}"]),
            self::sessionRecord('ev-only', $this->moment(6), ['tags.0' => "old topic {$tail}"]),
        );

        $run = $this->importFrom($source);

        $this->assertSame(["Fresh Topic {$tail}"], $this->categoryNames($this->broughtSession($source, 'ev-both')));
        $this->assertSame(1, $this->stored(Category::class)->where('name', "Old Topic {$tail}")->count(), 'No category is made beside the retired one.');
        $this->assertNotNull($retired->retired_at);
        $this->assertContains(['events', 'ev-only', 'This event has no tag, and an event here names at least one category.'], self::lines($this->notPlacedOf($run)));
        $this->assertNull($this->links()->where('source_reference', 'ev-only')->where('plugin_id', $source->recordId)->first());
    }

    public function test_an_event_with_no_tag_or_no_end_is_listed_not_placed_and_one_with_no_place_is_held_in_the_root_area(): void
    {
        $root = $this->rootArea();
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $noTag = self::sessionRecord('ev-no-tag', $start);
        $noTag = new ImportedRecord(ImportType::Events, 'ev-no-tag', array_filter($noTag->fields, static fn (string $name): bool => ! str_starts_with($name, 'tags.'), ARRAY_FILTER_USE_KEY));
        $noPlace = self::sessionRecord('ev-no-place', $start, [ImportFields::PLACE => null]);
        $noEnd = self::sessionRecord('ev-no-end', $start, [ImportFields::ENDS_AT => null]);
        $this->held->hold($source->name(), $noTag, $noPlace, $noEnd);

        $run = $this->importFrom($source);

        $this->assertSame([
            ['events', 'ev-no-tag', 'This event has no tag, and an event here names at least one category.'],
            ['events', 'ev-no-end', 'This event gives no end.'],
        ], self::lines($this->notPlacedOf($run)));
        $this->assertSame([], array_values(array_filter($this->sessionRequests($source), static fn (ImportRequest $request): bool => in_array('ev-no-end', $request->onlyRecords ?? [], true))), 'An outline that gives no end is never read in full.');
        $session = $this->broughtSession($source, 'ev-no-place');
        $this->assertHeldInTheRootArea($session, $root);
        $this->assertNotNull($session->published_at, 'Published, as the source shows it to everyone.');
        $this->assertSame(['ev-no-place'], $this->links()->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Event->value)->pluck('source_reference')->all(), 'Only the session with no place is brought.');
    }

    public function test_a_place_the_source_later_gives_moves_a_session_from_the_root_area_to_elsewhere_at_those_words(): void
    {
        $root = $this->rootArea();
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-no-place', $start, [ImportFields::PLACE => null]));
        $this->importFrom($source);
        $this->assertHeldInTheRootArea($this->broughtSession($source, 'ev-no-place'), $root);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-no-place', $start, [ImportFields::PLACE => 'The sample hall']));

        $run = $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-no-place');
        $this->assertSame([SessionPlaceType::Elsewhere, 'The sample hall', null, SessionImport::MOVE_REASON], [$session->place_type, $session->place_words, $this->firstAreaKey($session), $session->move_reason]);
        $this->assertSame(0, $this->stored(SessionArea::class)->where('session_id', $session->id)->count(), 'It books no area.');
        $this->assertSame([1, 0], [$run->changedCount, $run->madeCount]);
    }

    public function test_an_event_with_no_place_is_listed_not_placed_where_no_area_is_at_the_top(): void
    {
        $source = $this->sessionSource();
        $this->held->hold($source->name(), self::sessionRecord('ev-no-place', $this->moment(5), [ImportFields::PLACE => null]));
        DB::beginTransaction();
        try {
            // Every area at the top is retired in one statement outside the audit path, and rolled back with the run.
            $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('areas')->whereNull('parent_id')->whereNull('retired_at')->update(['retired_at' => now()]));
            $this->assertSame(0, $this->stored(Area::class)->whereNull('parent_id')->whereNull('retired_at')->count(), 'No area is at the top.');

            $run = $this->importFrom($source);

            $this->assertSame([['events', 'ev-no-place', 'This event gives no place.']], self::lines($this->notPlacedOf($run)));
            $this->assertSame("Give it a place at {$source->name()}", $this->entryOf($run, 'events', 'ev-no-place')->step);
            $this->assertSame(0, $this->links()->where('plugin_id', $source->recordId)->count());
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_session_an_admin_moved_from_the_root_area_to_another_area_is_left_there_by_the_next_run(): void
    {
        $root = $this->rootArea();
        $shop = $this->app->make(AreaFixture::class)->area('Shop');
        $source = $this->sessionSource();
        $record = self::sessionRecord('ev-no-place', $this->moment(5), [ImportFields::PLACE => null]);
        $this->held->hold($source->name(), $record);
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-no-place');
        $this->assertHeldInTheRootArea($session, $root);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->schedule($session, new SessionSchedule(null, null, [new BookedAreaInput($shop->id)], null, 'Moved to the shop.', byMove: true)));
        $this->assertSame($shop->key, $this->firstAreaKey($session));
        $before = $this->broughtSession($source, 'ev-no-place')->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $record);

        $run = $this->importFrom($source);

        $this->assertSame($before, $this->broughtSession($source, 'ev-no-place')->getAttributes());
        $this->assertSame([$shop->key], $this->stored(SessionArea::class)->where('session_id', $session->id)->pluck('area_id')->all(), 'It stays in the area it was moved to.');
        $this->assertSame([0, 0, 1], [$run->madeCount, $run->changedCount, $run->unchangedCount]);
        $this->assertSame([], $this->differencesOf($run), 'Nothing is listed.');
    }

    public function test_an_event_the_source_shows_to_its_admins_alone_is_made_a_draft(): void
    {
        $source = $this->sessionSource();
        $this->held->hold($source->name(), self::sessionRecord('ev-admins', $this->moment(5), [ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS]));

        $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-admins');
        $this->assertNull($session->published_at, 'A draft, never published.');
        $this->assertSame(ProgramAudience::Members, $this->programOf($session)->audience);
    }

    public function test_how_a_person_comes_is_here_with_the_prices_given_and_none_without_a_price(): void
    {
        $source = $this->source(['readsEvents']);
        $this->markEventTags($source, [self::TOPIC]);
        $start = $this->moment(5);
        $this->held->hold(
            $source->name(),
            self::sessionRecord('ev-both', $start),
            self::sessionRecord('ev-member', $start, [ImportFields::AUDIENCE => ImportFields::AUDIENCE_MEMBERS, ImportFields::NONMEMBER_PRICE => null]),
            self::sessionRecord('ev-free', $start, [ImportFields::MEMBER_PRICE => null, ImportFields::NONMEMBER_PRICE => null, ImportFields::SEAT_LIMIT => null]),
            self::sessionRecord('ev-everyone-member-only', $start, [ImportFields::NONMEMBER_PRICE => null]),
        );

        $run = $this->importFrom($source);

        $both = $this->broughtSession($source, 'ev-both');
        $member = $this->broughtSession($source, 'ev-member');
        $free = $this->broughtSession($source, 'ev-free');
        $this->assertSame([SessionRegistration::Here, 1500, 2500], [$this->programOf($both)->registration, ...$this->levelPrices($both)]);
        $this->assertSame([SessionRegistration::Here, 1500, null], [$this->programOf($member)->registration, ...$this->levelPrices($member)], 'A price not given is not offered.');
        $this->assertSame([SessionRegistration::None, null], [$this->programOf($free)->registration, $free->seat_limit]);
        $this->assertSame([[
            'events',
            'ev-everyone-member-only',
            'This event lacks what publishing it needs. It is for everyone and people register here, so it needs a nonmember\'s price, zero where it is free. Set it on the program.',
        ]], self::lines($this->notPlacedOf($run)), 'The checks of publishing refuse it, in their words.');
        $this->assertSame([], array_values(array_filter($this->sessionRequests($source), static fn (ImportRequest $request): bool => $request->outline)), 'A source that gives no outline is read in full.');
    }

    public function test_a_second_run_with_nothing_changed_changes_nothing(): void
    {
        $source = $this->sessionSource();
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5)));
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-1');
        $before = [$session->getAttributes(), $this->categoryNames($session)];
        $audits = $this->rows('audit_entries');

        $second = $this->importFrom($source);

        $after = $this->broughtSession($source, 'ev-1');
        $this->assertSame($before, [$after->getAttributes(), $this->categoryNames($after)]);
        $this->assertSame([0, 0, 1], [$second->madeCount, $second->changedCount, $second->unchangedCount]);
        $this->assertSame([], $this->differencesOf($second), 'Nothing is listed.');
        $this->assertSame($audits, $this->rows('audit_entries'), 'Nothing is written.');
    }

    public function test_a_change_at_the_source_changes_the_program_it_made_and_a_move_gives_its_reason(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start->addDay(), [ImportFields::TITLE => 'Sample Session renamed', ImportFields::SEAT_LIMIT => 20]));

        $run = $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame([1, 0], [$run->changedCount, $run->madeCount]);
        $program = $this->programOf($session);
        $this->assertSame(['Sample Session renamed', 20, SessionImport::MOVE_REASON], [$program->name, $program->seats, $session->move_reason]);
        $this->assertNotNull($session->moved_at);
        $this->assertSame([$start->addDay()->getTimestamp(), $start->addDay()->addHours(2)->getTimestamp()], $this->timesOf($session), 'The event is moved.');
    }

    public function test_a_change_refused_changes_nothing_and_is_a_difference(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start));
        $this->importFrom($source);
        $before = $this->broughtSession($source, 'ev-1')->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ImportFields::TITLE => 'Another title']));

        $run = $this->importFrom($source);

        $this->assertSame($before, $this->broughtSession($source, 'ev-1')->getAttributes(), 'Nothing of it changes, its title included.');
        $this->assertSame([['events', 'ev-1', 'This event differs here, and is not changed: This event is shown at the source to its admins alone, and a published event is never taken back.', null]], $this->differencesOf($run));
        $this->assertSame(0, $run->changedCount);
    }

    public function test_an_event_the_source_no_longer_gives_is_canceled_here_with_its_brought_registrations_and_those_made_here_are_left_to_the_cancels_listener(): void
    {
        $source = $this->sessionSource();
        $person = $this->people->person();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link((int) $source->recordId, ImportLinkType::Person, 'pe-1', $person->id));
        $start = $this->moment(5);
        $kept = self::sessionRecord('ev-kept', $start);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [
            ImportFields::registrationField(0, ImportFields::REGISTRATION_ID) => 're-1',
            ImportFields::registrationField(0, ImportFields::REGISTRATION_PERSON) => 'pe-1',
            ImportFields::registrationField(0, ImportFields::REGISTRATION_GUESTS) => 0,
        ]), $kept);
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-1');
        $brought = $this->stored(Registration::class)->whereKey($this->links()->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Registration->value)->where('source_reference', 're-1')->sole()->localId())->sole();
        $registrant = $this->people->person();
        $madeHere = new Registration([
            'session_id' => $session->id,
            'pricing_level_id' => $this->app->make(SessionRepository::class)->rulesOf($session)->first()->key,
            'person_id' => $registrant->id,
            'registered_by_person_id' => $registrant->id,
            'price_for' => SessionPriceFor::Member,
            'price_amount' => 0,
            'price_currency' => 'USD',
            'without_charge' => true,
            'reason' => 'Given at the desk.',
            'guest_count' => 0,
            'confirmed_at' => CarbonImmutable::now(),
        ]);
        DB::transaction(static fn (): bool => $madeHere->save());
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $kept);
        $this->importFrom($source, true);
        $this->assertNull($this->broughtSession($source, 'ev-1')->canceled_at, 'A dry run cancels nothing.');
        $this->assertSame([], $this->cancelJobsOf($session), 'And pushes no job: the row rolls back with the run.');

        $run = $this->importFrom($source);

        $canceled = $this->broughtSession($source, 'ev-1');
        $this->assertSame(SessionImport::CANCEL_REASON, $canceled->cancel_reason);
        $this->assertNotNull($canceled->canceled_at);
        $this->assertSame(Registrations::BROUGHT_CANCEL_REASON, $this->stored(Registration::class)->whereKey($brought->id)->sole()->cancel_reason, 'The registration the import brought is canceled with it, silently.');
        $this->assertNull($this->stored(Registration::class)->whereKey($madeHere->id)->sole()->canceled_at, 'The one made here waits for the listener.');
        $this->assertSame([ImportLinkEnd::Gone, ImportLinkEnd::Gone], [$this->links()->where('plugin_id', $source->recordId)->where('source_reference', 'ev-1')->sole()->end_type, $this->links()->where('plugin_id', $source->recordId)->where('source_reference', 're-1')->sole()->end_type]);
        $this->assertContains(['events', 'ev-1', SessionImport::GONE, null], $this->differencesOf($run));
        $this->assertContains(['events here that the source no longer gives', 0, 0], $this->comparison($run));
        $jobs = $this->cancelJobsOf($canceled);
        $this->assertCount(1, $jobs, 'The run pushes the listener of a canceled session itself, its hook going nowhere under the import.');
        $this->assertSame([null, null], [$jobs[0]->hook->causedByPersonId, $jobs[0]->hook->causedByIntegrationKeyId], 'As the system, naming nobody.');

        $jobs[0]->handle($this->app->make(HookListeners::class));

        $this->assertNotNull($this->stored(Registration::class)->whereKey($madeHere->id)->sole()->canceled_at, 'The listener cancels the one made here, as after an admin\'s cancel.');
    }

    public function test_an_event_the_source_no_longer_gives_that_was_changed_here_is_left_and_listed(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $kept = self::sessionRecord('ev-kept', $start);
        $this->held->hold($source->name(), self::sessionRecord('ev-changed', $start), $kept);
        $this->importFrom($source);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($this->broughtSession($source, 'ev-changed'), [$this->people->person()]));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $kept);

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtSession($source, 'ev-changed')->canceled_at);
        $this->assertContains(['events', 'ev-changed', SessionImport::GONE_CHANGED_HERE, null], $this->differencesOf($run));
        $this->assertContains(['events here that the source no longer gives', 0, 1], $this->comparison($run), 'It stays a conflict.');
    }

    public function test_an_event_the_source_no_longer_gives_that_has_ended_is_kept_as_history(): void
    {
        $source = $this->sessionSource();
        $kept = self::sessionRecord('ev-kept', $this->moment(5));
        $this->held->hold($source->name(), self::sessionRecord('ev-past', $this->moment(-5)), $kept);
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $kept);

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtSession($source, 'ev-past')->canceled_at, 'Nothing of it changes.');
        $this->assertSame(ImportLinkEnd::Gone, $this->links()->where('plugin_id', $source->recordId)->where('source_reference', 'ev-past')->sole()->end_type);
        $this->assertSame([], array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[1] === 'ev-past')));
    }

    public function test_an_ended_event_is_read_in_full_once_after_its_end_and_again_when_its_end_moves(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(-10);
        $this->held->hold($source->name(), self::sessionRecord('ev-past', $start));
        $this->importFrom($source);
        $this->assertNotNull($this->broughtSession($source, 'ev-past')->published_at, 'An event over is brought published all the same.');
        $kept = $this->stored(ImportedDocument::class)->where('plugin_id', $source->recordId)->where('type', 'events')->where('source_reference', 'ev-past')->sole();
        $this->assertTrue($kept->brought);
        $this->held->forgetRequests($source->name());

        $this->importFrom($source);

        $this->assertSame([], $this->fullSessionReads($source), 'It is not read in full again.');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-past', $start->addHour()));
        $this->held->forgetRequests($source->name());

        $this->importFrom($source);

        $this->assertSame([['ev-past']], array_map(static fn (ImportRequest $request): ?array => $request->onlyRecords, $this->fullSessionReads($source)), 'Its end moved, so it is read in full again.');
    }

    public function test_a_run_past_its_share_leaves_events_still_to_bring_and_the_next_run_brings_them(): void
    {
        $source = $this->sessionSource();
        $this->settings->set(ImportSettings::RUN_SECONDS, ImportSettings::LEAST_RUN_SECONDS);
        // One read in full takes more than the run's share, and the guard lets a call take that long.
        $this->settings->set(IntegrationSettings::CALL_SECONDS, self::SLOW_SECONDS + 1);
        $records = [];
        for ($n = 1; $n <= self::ENDED_EVENTS; $n++) {
            $records[] = self::sessionRecord("ev-{$n}", $this->moment(-40 + $n));
        }
        $this->held->hold($source->name(), ...$records);
        $this->held->slowFullReads($source->name(), self::SLOW_SECONDS);

        $first = $this->importFrom($source);

        $left = self::ENDED_EVENTS - ImportEngine::FULL_READ_EVENTS;
        $this->assertSame(2 * ImportEngine::FULL_READ_EVENTS, $first->madeCount, 'One group is read, the newest first: each event, and the program of type event made for its title.');
        $this->assertContains([ImportComparison::EVENTS_TO_BRING, $left, 0], $this->comparison($first), 'What waits is counted, never listed.');
        $this->assertNotNull($this->links()->where('plugin_id', $source->recordId)->where('source_reference', 'ev-'.self::ENDED_EVENTS)->first());
        $this->assertNull($this->links()->where('plugin_id', $source->recordId)->where('source_reference', 'ev-1')->first());

        $second = $this->importFrom($source);

        $this->assertSame(2 * $left, $second->madeCount);
        $this->assertContains([ImportComparison::EVENTS_TO_BRING, 0, 0], $this->comparison($second));
        $this->assertContains(['events', self::ENDED_EVENTS, self::ENDED_EVENTS], $this->comparison($second));
    }

    public function test_each_run_that_reads_one_group_brings_events_not_brought_before_and_then_reads_the_soonest_linked(): void
    {
        $source = $this->sessionSource();
        $this->settings->set(ImportSettings::RUN_SECONDS, ImportSettings::LEAST_RUN_SECONDS);
        $this->settings->set(IntegrationSettings::CALL_SECONDS, self::SLOW_SECONDS + 1);
        $records = [];
        for ($n = 1; $n <= self::COMING_GROUPS * ImportEngine::FULL_READ_EVENTS; $n++) {
            $records[] = self::sessionRecord("ev-{$n}", $this->moment($n));
        }
        $this->held->hold($source->name(), ...$records);
        $this->held->slowFullReads($source->name(), self::SLOW_SECONDS);
        $groups = [];

        for ($run = 0; $run <= self::COMING_GROUPS; $run++) {
            $this->held->forgetRequests($source->name());
            $this->importFrom($source);
            $groups[] = array_merge(...array_map(static fn (ImportRequest $request): array => $request->onlyRecords ?? [], $this->fullSessionReads($source)));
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
        $source = $this->sessionSource();
        $this->settings->set(ImportSettings::RUN_SECONDS, ImportSettings::LEAST_RUN_SECONDS);
        $this->settings->set(IntegrationSettings::CALL_SECONDS, self::SLOW_SECONDS + 1);
        $records = [];
        for ($n = 1; $n <= self::EACH_SORT; $n++) {
            $records[] = self::sessionRecord("ev-u{$n}", $this->moment($n), [ImportFields::tagField(0) => null]);
            $records[] = self::sessionRecord("ev-p{$n}", $this->moment(self::EACH_SORT + $n));
        }
        $this->held->hold($source->name(), ...$records);
        $this->held->slowFullReads($source->name(), self::SLOW_SECONDS);
        $ids = static fn (string $sort, int $from, int $to): array => array_map(static fn (int $n): string => "ev-{$sort}{$n}", range($from, $to));
        $runs = [];

        for ($run = 0; $run < 3; $run++) {
            $runs[] = $this->runReadingSessions($source);
        }
        $this->held->slowFullReads($source->name(), 0);
        $runs[] = $this->runReadingSessions($source);

        $this->assertSame($ids('u', 1, 25), $runs[0][0]);
        $this->assertSame([...$ids('u', 26, 30), ...$ids('p', 1, 20)], $runs[1][0], 'Those not tried yet come before those a run could not place.');
        $this->assertSame([...$ids('p', 21, 30), ...$ids('p', 1, 15)], $runs[2][0], 'Those a run could not place come after the linked ones.');
        $this->assertSame(self::EACH_SORT, $this->links()->where('plugin_id', $source->recordId)->where('type', 'event')->count(), 'Every one that can be placed is brought within three runs.');
        $this->assertSame([...$ids('p', 1, 30), ...$ids('u', 1, 30)], $runs[3][0], 'Those that cannot be placed are tried again, after the others.');
        $this->assertSame([$ids('u', 1, 25), $ids('u', 26, 30), [], $ids('u', 1, 30)], array_map(static fn (array $one): array => $one[1], $runs), 'Each is listed not placed whenever it is read.');
        $this->assertSame(['This event has no tag, and an event here names at least one category.'], array_values(array_unique(array_map(static fn (UnplacedEntry $entry): string => $entry->reason, $this->notPlacedOf($runs[3][2])))));
    }

    public function test_a_run_that_changes_who_can_come_keeps_the_age_lines_set_here(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start));
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-1');
        $set = $this->app->make(Programs::class)->change($this->programOf($session), new ProgramChange(null, null, null, false, null, false, null, [['fromAge' => 16, 'line' => AgeLine::WithGuardian]], ProgramAudience::Everyone));
        $this->assertInstanceOf(Program::class, $set);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [ImportFields::AUDIENCE => ImportFields::AUDIENCE_MEMBERS]));

        $run = $this->importFrom($source);

        $this->assertSame(1, $run->changedCount);
        $after = $this->programOf($this->broughtSession($source, 'ev-1'));
        $this->assertSame(ProgramAudience::Members, $after->audience);
        $lines = $this->stored(ProgramAgeLine::class)->where('program_id', $after->id)->get()->map(static fn (ProgramAgeLine $row): array => [$row->from_age, $row->line])->all();
        $this->assertSame([[16, AgeLine::WithGuardian]], $lines);
    }

    public function test_a_program_it_made_that_was_changed_here_is_left_and_listed(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start));
        $this->importFrom($source);
        $program = $this->programOf($this->broughtSession($source, 'ev-1'));
        $this->assertInstanceOf(Program::class, $this->app->make(Programs::class)->change($program, new ProgramChange(null, 'Told here.', null, false, null, false, null, null)));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [ImportFields::TITLE => 'Sample Session renamed', ImportFields::SEAT_LIMIT => 20]));

        $run = $this->importFrom($source);

        $after = $this->programOf($this->broughtSession($source, 'ev-1'));
        $this->assertSame([self::titleOf('ev-1'), 'Told here.', 12], [$after->name, $after->description, $after->seats]);
        $this->assertContains(['events', 'ev-1', SessionImport::PROGRAM_CHANGED_HERE, null], $this->differencesOf($run));
    }

    public function test_a_program_it_made_whose_event_comes_to_have_no_price_takes_no_registration_and_one_that_gains_a_price_registers_here(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [ImportFields::MEMBER_PRICE => null, ImportFields::NONMEMBER_PRICE => null]));

        $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame([SessionRegistration::None, null, null], [$this->programOf($session)->registration, ...$this->levelPrices($session)], 'No price at the source: no prices, and nobody registers.');

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [ImportFields::MEMBER_PRICE => 500, ImportFields::NONMEMBER_PRICE => 1000]));

        $this->importFrom($source);

        $this->assertSame([SessionRegistration::Here, 500, 1000], [$this->programOf($session)->registration, ...$this->levelPrices($session)], 'A price at the source: people register here.');
    }

    public function test_a_dry_run_writes_no_event_and_no_category(): void
    {
        $tail = $this->tail();
        $source = $this->sessionSource(["Dry Topic {$tail}"]);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), ['tags.0' => "Dry Topic {$tail}"]));
        $sessions = $this->rows('sessions');

        $run = $this->importFrom($source, dryRun: true);

        $this->assertSame(2, $run->madeCount, 'It reports what a real run would make: the session and its program.');
        $this->assertSame($sessions, $this->rows('sessions'));
        $this->assertSame(0, $this->stored(Category::class)->where('name', "Dry Topic {$tail}")->count());
        $this->assertSame(0, $this->links()->where('plugin_id', $source->recordId)->count());
    }

    public function test_a_run_announces_nothing_tells_nobody_lists_nothing_and_charges_nobody(): void
    {
        $source = $this->sessionSource();
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(6), [ImportFields::TITLE => 'Moved and renamed']));
        $tables = ['hook_outbox', 'messages', 'session_listings', 'invoices', 'payments', 'charges'];
        // The Membership role is told what a run made (ImportRecordsMadeNotices), each holder of it any test
        // left with an address; that notice is about the admin's own work and is no message of the sessions.
        $rows = fn (string $table): int => $table === 'messages'
            ? DB::table('messages')->where(static fn (QueryBuilder $query): QueryBuilder => $query->whereNull('notification_key')->orWhere('notification_key', '<>', ImportRecordsMadeNotices::RECORDS_MADE))->count()
            : $this->rows($table);
        $before = array_map($rows, $tables);
        $this->held->hold($source->name(), self::sessionRecord('ev-2', $this->moment(7)), self::sessionRecord('ev-3', $this->moment(8), [ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS]));

        $run = $this->importFrom($source);

        $this->assertSame([4, 1], [$run->madeCount, $run->changedCount], 'Two sessions, each with the program of type event made for its title, and one moved.');
        $this->assertSame($before, array_map($rows, $tables), 'No hook, no message of the sessions, no listing and no row of the ledger.');
    }

    public function test_an_event_made_here_is_never_touched(): void
    {
        $source = $this->sessionSource();
        $tail = $this->tail();
        $category = Categories::getDetails($this->categories()->create("Made Here {$tail}"));
        $start = $this->moment(5);
        $here = $this->app->make(SessionFixture::class)->event('Sample Session ev-1', [$category], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The sample hall'), $start, ['registration' => SessionRegistration::None]);
        $before = $here->refresh()->getAttributes();
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start));

        $this->importFrom($source);

        $this->assertSame($before, $here->refresh()->getAttributes());
        $this->assertNotSame($here->id, $this->broughtSession($source, 'ev-1')->id, 'The source\'s event is made beside it.');
    }

    public function test_only_an_import_run_brings_an_event(): void
    {
        $this->expectException(\LogicException::class);

        $this->app->make(SessionRepository::class)->bring(new SessionInput([]), new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The sample hall'), new SessionTimesInput($this->moment(3)->toDateTimeImmutable(), $this->moment(3)->addHour()->toDateTimeImmutable()), true);
    }

    public function test_while_a_link_cannot_name_an_event_a_run_reads_none(): void
    {
        $source = $this->sessionSource();
        $this->held->hold($source->name(), self::personRecord('pe-1', 'Sample Person'), self::sessionRecord('ev-1', $this->moment(5)));
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE import_links DROP COLUMN session_id');
            });

            $run = $this->importFrom($source);

            $this->assertSame(ImportRunState::Finished, $run->state);
            $this->assertSame(1, $run->madeCount, 'The person is placed.');
            $this->assertSame([], $this->sessionRequests($source), 'No event is read.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_an_event_whose_whole_title_matches_one_program_in_another_case_and_punctuation_is_made_a_published_class_taught_by_its_host_with_nothing_of_its_own(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        [$host, $reference] = $this->host($source, $program);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => str_replace(' ', '-', mb_strtoupper($program->name)).'!', ImportFields::instructorField(0) => $reference]));

        $run = $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame([$program->id, null, null, null], [$session->program_id, $session->title, $session->description, $session->note], 'A class of the program, with no text of its own.');
        $this->assertNotNull($session->published_at);
        $rules = $this->app->make(SessionRepository::class)->rulesOf($session);
        $this->assertSame([$program->name, 1500, 2500, 12], [$rules->title, $rules->first()->memberPrice?->amount, $rules->first()->nonmemberPrice?->amount, $rules->seats], 'Its program\'s name, prices and seats.');
        $this->assertSame([$host->id], $this->instructorKeys($session));
        $this->assertSame([], $this->categoryNames($session), 'The tags bring no category to its program.');
        $this->assertSame([], $this->sessionDifferencesOf($run));
        $this->assertSame(1, $run->madeCount);
    }

    public function test_a_matched_event_that_is_over_is_made_a_published_class_with_its_instructors_as_any_class_of_the_past_and_nobody_is_told(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        [$host, $reference] = $this->host($source, $program);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(-10), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));
        $request = $this->waitingOn($program);
        $tables = ['hook_outbox', 'jobs', 'messages', 'session_listings'];
        $before = array_map($this->rows(...), $tables);

        $run = $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $repository = $this->app->make(SessionRepository::class);
        $this->assertSame([$program->id, SessionState::Published, [$host->id]], [$session->program_id, $session->state(), $this->instructorKeys($session)]);
        $this->assertTrue($repository->isOver($session), 'A published class of the past, as any class over is.');
        $this->assertSame([], $this->sessionDifferencesOf($run));
        $this->assertSame($before, array_map($this->rows(...), $tables), 'No hook, no notice queued for the instructor named or for the person waiting on its program, no message and no listing.');
        $this->assertNull($request->refresh()->ended_at, 'A class over when it arrives ends no request.');
    }

    public function test_several_classes_of_one_program_in_one_run_tell_each_person_waiting_once_with_the_requests_own_hook(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        [, $host] = $this->host($source, $program);
        $waiting = [$this->waitingOn($program), $this->waitingOn($program)];
        $this->held->hold(
            $source->name(),
            self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $host]),
            self::sessionRecord('ev-2', $this->moment(7), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $host]),
        );

        $this->importFrom($source);

        $sessions = [$this->broughtSession($source, 'ev-1')->id, $this->broughtSession($source, 'ev-2')->id];
        foreach ($waiting as $request) {
            $this->assertSame(1, $this->scheduledNotices($request), 'Each person waiting is told once, however many classes of the program arrive.');
            $this->assertSame(SessionRequestEnd::Scheduled, $request->refresh()->ended_as);
            $this->assertContains($request->session_id, $sessions);
            $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::SessionRequestScheduled->value)->where('ids->sessionRequestId', $request->public_id)->count(), 'The request\'s end announces its hook, as a class published here does.');
        }
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::SessionPublished->value)->whereIn('ids->sessionId', [$this->broughtSession($source, 'ev-1')->public_id, $this->broughtSession($source, 'ev-2')->public_id])->count(), 'The classes brought are not announced.');
    }

    public function test_a_dry_run_tells_nobody_waiting_and_ends_no_request(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        [, $host] = $this->host($source, $program);
        $request = $this->waitingOn($program);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $host]));

        $this->importFrom($source, dryRun: true);

        $this->assertSame(0, $this->scheduledNotices($request));
        $this->assertNull($request->refresh()->ended_at);
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::SessionRequestScheduled->value)->where('ids->sessionRequestId', $request->public_id)->count());
    }

    public function test_classes_a_run_brings_tell_each_person_waiting_on_their_program_once_and_a_later_run_tells_nobody_again(): void
    {
        $source = $this->classSource();
        [$first, $second] = [$this->program(), $this->program()];
        [, $firstHost] = $this->host($source, $first);
        [, $secondHost] = $this->host($source, $second);
        $waiting = [$this->waitingOn($first), $this->waitingOn($first), $this->waitingOn($second)];
        $records = [
            self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $first->name, ImportFields::instructorField(0) => $firstHost]),
            self::sessionRecord('ev-2', $this->moment(6), [ImportFields::TITLE => $second->name, ImportFields::instructorField(0) => $secondHost]),
        ];
        $this->held->hold($source->name(), ...$records);

        $this->importFrom($source);

        $sessions = [$this->broughtSession($source, 'ev-1'), $this->broughtSession($source, 'ev-2')];
        foreach ($waiting as $index => $request) {
            $this->assertSame(1, $this->scheduledNotices($request), 'Each person waiting is told once.');
            $this->assertSame([SessionRequestEnd::Scheduled, $sessions[$index < 2 ? 0 : 1]->id], [$request->refresh()->ended_as, $request->session_id], 'Told of the class of their own program.');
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
        $program = $this->program();
        [, $reference] = $this->host($source, $program);
        $request = $this->waitingOn($program);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [ImportFields::TITLE => $program->name, ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ImportFields::instructorField(0) => $reference]));
        $this->importFrom($source);
        $this->assertSame(0, $this->scheduledNotices($request));
        $this->assertNull($request->refresh()->ended_at);

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));
        $this->importFrom($source);

        $this->assertSame(SessionState::Published, $this->broughtSession($source, 'ev-1')->state());
        $this->assertSame(1, $this->scheduledNotices($request), 'Published by a later run, the class tells the person waiting.');
    }

    public function test_a_matched_event_the_source_shows_to_its_admins_alone_is_made_a_draft_class_with_its_instructors(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        [$host, $reference] = $this->host($source, $program);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ImportFields::instructorField(0) => $reference]));

        $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame([$program->id, SessionState::Draft, [$host->id]], [$session->program_id, $session->state(), $this->instructorKeys($session)]);
    }

    public function test_a_class_whose_source_differs_from_its_program_in_prices_and_seats_is_brought_and_each_difference_listed(): void
    {
        $source = $this->classSource();
        $program = $this->program(2000, 3500, 6);
        [, $reference] = $this->host($source, $program);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));

        $run = $this->importFrom($source);

        $this->assertSame($program->id, $this->broughtSession($source, 'ev-1')->program_id);
        $shown = fn (int $amount): string => LedgerAmounts::words(new Money($amount, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)));
        $this->assertSame([
            "This event's member price at the source is {$shown(1500)}, and its program's is {$shown(2000)}. A session's prices are its program's.",
            "This event's nonmember price at the source is {$shown(2500)}, and its program's is {$shown(3500)}. A session's prices are its program's.",
            "This event's seat limit at the source is 12, and its program's is 6. A session's seats are its program's.",
        ], array_column($this->sessionDifferencesOf($run), 2));
    }

    public function test_an_event_matching_more_than_one_program_a_person_made_is_made_a_session_of_an_event_listed_and_counted(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $programs = $this->app->make(ProgramFixture::class);
        foreach (["Router Basics {$tail}", "Router-Basics {$tail}"] as $name) {
            $programs->program(new NewProgram($name, 'A sample program.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, [], ProgramType::ClassProgram));
        }
        $this->held->hold($source->name(), self::sessionRecord('ev-two', $this->moment(6), [ImportFields::TITLE => "router basics {$tail}"]));

        $run = $this->importFrom($source);

        $this->assertEventProgram($this->broughtSession($source, 'ev-two'));
        $this->assertSame([['events', 'ev-two', "This event matches more than one program: Router Basics {$tail}, Router-Basics {$tail}.", null]], $this->eventDifferencesOf($run));
        $comparison = $this->comparison($run);
        $this->assertContains([ImportComparison::EVENTS_MATCHING_MANY_PROGRAMS, 1, 0], $comparison);
        $this->assertContains([ImportComparison::PROGRAMS_MADE, 1, 0], $comparison, 'The program of type event of its own title.');
    }

    public function test_an_event_whose_title_only_holds_a_programs_name_is_made_a_session_of_an_event_listed_with_the_programs_and_counted(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $programs = $this->app->make(ProgramFixture::class);
        foreach (["Intro to Brazing {$tail}", "Shop Safety {$tail}"] as $name) {
            $programs->program(new NewProgram($name, 'A sample program.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, [], ProgramType::ClassProgram));
        }
        $this->held->hold(
            $source->name(),
            self::sessionRecord('ev-session', $this->moment(5), [ImportFields::TITLE => "Intro to Brazing {$tail} - Evening"]),
            self::sessionRecord('ev-advanced', $this->moment(6), [ImportFields::TITLE => "Advanced Joining (Prerequisite: Intro to Brazing {$tail})"]),
            self::sessionRecord('ev-both', $this->moment(7), [ImportFields::TITLE => "Intro to Brazing {$tail} | Shop Safety {$tail}"]),
        );

        $run = $this->importFrom($source);

        foreach (['ev-session', 'ev-advanced', 'ev-both'] as $externalId) {
            $this->assertEventProgram($this->broughtSession($source, $externalId), "{$externalId} is an event of type Event.");
        }
        $this->assertSame([
            ['events', 'ev-session', "This event's title holds the name of the program Intro to Brazing {$tail}. It was left an event of type Event.", null],
            ['events', 'ev-advanced', "This event's title holds the name of the program Intro to Brazing {$tail}. It was left an event of type Event.", null],
            ['events', 'ev-both', "This event's title holds the names of the programs Intro to Brazing {$tail}, Shop Safety {$tail}. It was left an event of type Event.", null],
        ], $this->eventDifferencesOf($run));
        $comparison = $this->comparison($run);
        $this->assertContains([ImportComparison::EVENTS_HOLDING_A_PROGRAM_NAME, 3, 0], $comparison);
        $this->assertContains([ImportComparison::PROGRAMS_MADE, 3, 0], $comparison, 'A program of type event of each title\'s own.');
    }

    public function test_a_second_run_with_nothing_changed_lists_and_counts_the_unmatched_events_again_but_not_one_changed_here(): void
    {
        $source = $this->sessionSource(['Social']);
        $tail = $this->tail();
        foreach (["Router Basics {$tail}", "Router-Basics {$tail}", "Lathe Basics {$tail}"] as $name) {
            $this->app->make(ProgramFixture::class)->program(new NewProgram($name, 'A sample program.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, [], ProgramType::ClassProgram));
        }
        $this->held->hold(
            $source->name(),
            self::sessionRecord('ev-two', $this->moment(6), [ImportFields::TITLE => "Router Basics {$tail}"]),
            self::sessionRecord('ev-part', $this->moment(7), [ImportFields::TITLE => "Lathe Basics {$tail}: Evening"]),
            self::sessionRecord('ev-changed', $this->moment(8), [ImportFields::TITLE => "Social Night {$tail}", ImportFields::tagField(0) => 'social']),
        );
        $first = $this->importFrom($source);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($this->broughtSession($source, 'ev-changed'), [$this->people->person()]));

        $second = $this->importFrom($source);

        $listed = [
            ['events', 'ev-two', "This event matches more than one program: Router Basics {$tail}, Router-Basics {$tail}.", null],
            ['events', 'ev-part', "This event's title holds the name of the program Lathe Basics {$tail}. It was left an event of type Event.", null],
        ];
        $this->assertSame($listed, $this->eventDifferencesOf($first), 'An event that a tag marks an event of type Event matches nothing to list.');
        $this->assertContains([ImportComparison::typeEventsTagged('Social'), 1, 0], $this->comparison($first), 'Counted by the tag as the setting has it.');
        $this->assertSame([['events', 'ev-changed', SessionImport::CHANGED_HERE, null], ...$listed], $this->eventDifferencesOf($second), 'The same again, and nothing of the event changed here but that it is left.');
        $this->assertSame([0, 2, 1], [$second->changedCount, $second->unchangedCount, $second->refusedCount]);
        $comparison = $this->comparison($second);
        foreach ([ImportComparison::EVENTS_MATCHING_MANY_PROGRAMS, ImportComparison::EVENTS_HOLDING_A_PROGRAM_NAME] as $measure) {
            $this->assertContains([$measure, 1, 0], $comparison);
        }
        $this->assertNotContains(ImportComparison::typeEventsTagged('Social'), array_column($comparison, 0), 'An event changed here is not counted.');
    }

    public function test_an_event_with_a_tag_marking_a_session_of_an_event_is_one_whatever_its_title_and_one_with_no_tag_is_in_the_named_category(): void
    {
        $source = $this->sessionSource(['Social Hour']);
        $program = $this->program();
        $category = $this->categories()->create('Gatherings '.$this->tail());
        $this->settings->set(ImportSettings::UNTAGGED_EVENT_CATEGORY, [$source->name() => $category->public_id]);
        $noTag = self::sessionRecord('ev-no-tag', $this->moment(6));
        $noTag = new ImportedRecord(ImportType::Events, 'ev-no-tag', array_filter($noTag->fields, static fn (string $name): bool => ! str_starts_with($name, 'tags.'), ARRAY_FILTER_USE_KEY));
        $this->held->hold($source->name(), self::sessionRecord('ev-tagged', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::tagField(0) => ' social hour ', ImportFields::tagField(1) => 'Laser Cutter']), $noTag);

        $run = $this->importFrom($source);

        $this->assertEventProgram($this->broughtSession($source, 'ev-tagged'), 'A tag that marks an event of type Event makes one, though its title is a program\'s.');
        $untagged = $this->broughtSession($source, 'ev-no-tag');
        $this->assertEventProgram($untagged);
        $this->assertSame([$category->name], $this->categoryNames($untagged));
        $comparison = $this->comparison($run);
        $this->assertContains([ImportComparison::typeEventsTagged('Social Hour'), 1, 0], $comparison);
        $this->assertContains([ImportComparison::TYPE_EVENTS_UNTAGGED, 1, 0], $comparison);
        $this->assertContains([ImportComparison::PROGRAMS_MADE, 2, 0], $comparison, 'A program of type event of each title\'s own.');
    }

    public function test_an_event_whose_title_is_listed_is_an_event_whatever_its_subject_tag_makes_a_program_of_type_event_and_is_counted_by_its_title(): void
    {
        $source = $this->classSource();
        $title = 'Repair Cafe '.$this->tail();
        $this->settings->set(ImportSettings::EVENT_TITLES, [$source->name() => [mb_strtoupper($title).'!']]);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::tagField(0) => 'Electronics']));

        $first = $this->importFrom($source);

        $this->assertEventProgram($this->broughtSession($source, 'ev-1'), 'An event of type Event.');
        $this->assertSame(1, $this->links()->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Program->value)->count(), 'A program of type event is made for its title, and no class.');
        $this->assertContains([ImportComparison::PROGRAMS_MADE, 1, 0], $this->comparison($first));

        $second = $this->importFrom($source);

        $this->assertContains([ImportComparison::TYPE_EVENTS_BY_TITLE, 1, 0], $this->comparison($second), 'Counted by its title, on a run that finds it linked.');
    }

    public function test_a_session_of_an_event_that_a_later_run_finds_matching_a_program_stays_an_event_and_is_listed(): void
    {
        $source = $this->sessionSource();
        $tail = $this->tail();
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => "Lathe Basics {$tail}"]));
        $this->importFrom($source);
        $this->app->make(ProgramFixture::class)->program(new NewProgram("Lathe Basics {$tail}", 'A sample program.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, [], ProgramType::ClassProgram));

        $run = $this->importFrom($source);

        $this->assertEventProgram($this->broughtSession($source, 'ev-1'));
        $this->assertSame([['events', 'ev-1', "This event now matches the program Lathe Basics {$tail}. An event brought as an event of type Event stays one.", null]], $this->differencesOf($run));
    }

    public function test_a_host_not_linked_to_a_person_here_is_listed_and_the_others_named(): void
    {
        $source = $this->sessionSource();
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::instructorField(0) => 'pe-nobody', ImportFields::instructorField(1) => $reference]));

        $run = $this->importFrom($source);

        $this->assertSame([$host->id], $this->instructorKeys($this->broughtSession($source, 'ev-1')));
        $this->assertContains(['events', 'ev-1', 'This event\'s host pe-nobody is not a person here yet, so they are not named an instructor.', null], $this->differencesOf($run));
    }

    public function test_a_host_here_not_on_a_classs_list_is_added_to_it_and_named_on_the_session(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        $this->host($source, $program);
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));

        $run = $this->importFrom($source);

        $class = $this->stored(Program::class)->whereKey($program->id)->sole();
        $this->assertSame([GrantMethod::Import, null], $this->grantOf((int) $class->instructor_certification_id, $host), 'They hold its certification for its teachers by the import\'s grant.');
        $this->assertSame([$host->id], $this->app->make(ProgramInstructors::class)->activeOf($class, [$host]), 'Active for the program at once.');
        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame([SessionState::Published, [$host->id]], [$session->state(), $this->instructorKeys($session)]);
        $this->assertSame([], $this->sessionDifferencesOf($run));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));

        $again = $this->importFrom($source);

        $this->assertSame([0, 1, 0], [$again->changedCount, $again->unchangedCount, $again->refusedCount], 'The next run counts the session unchanged.');
    }

    public function test_a_class_that_names_no_certification_for_its_teachers_is_given_one_in_no_area_held_by_its_host(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        $this->assertNull($program->instructor_certification_id);
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));

        $this->importFrom($source);

        $certification = $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->sole();
        $this->assertSame(['Instructor: '.$program->name, null], [$certification->name, $certification->area_id]);
        $this->assertSame([GrantMethod::Import, null], $this->grantOf($certification->id, $host));
        $this->assertSame([$host->id], $this->instructorKeys($this->broughtSession($source, 'ev-1')));
    }

    public function test_a_host_is_added_to_a_class_whose_certification_for_its_teachers_carries_permissions(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        $this->host($source, $program);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->sole();
        $this->carry($certification, [Permission::MembersPersonView]);
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));

        $run = $this->importFrom($source);

        $this->assertSame([GrantMethod::Import, null], $this->grantOf($certification->id, $host));
        $this->assertSame([$host->id], $this->instructorKeys($this->broughtSession($source, 'ev-1')));
        $this->assertSame([], $this->sessionDifferencesOf($run));
    }

    public function test_a_host_an_admin_took_off_a_classs_list_is_added_again_by_the_next_run_that_finds_them_hosting(): void
    {
        $this->swap(Authorizer::class, $this->app->make(PermissionFunction::class));
        $source = $this->classSource();
        $program = $this->program();
        [$host, $reference] = $this->host($source, $program);
        $admin = $this->people->withSignIn();
        $this->grantRoleWithEveryPermission($admin);
        $instructors = $this->app->make(ProgramInstructors::class);
        $this->assertTrue($instructors->remove($this->app->make(CallerFixture::class)->caller($admin), $program, $host));
        $this->assertFalse($instructors->lists($program, $host));
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));

        $this->importFrom($source);

        $this->assertTrue($instructors->lists($program, $host), 'Back on the list.');
        $holdings = $this->stored(CertificationHolding::class)->where('certification_id', $program->instructor_certification_id)->where('person_id', $host->id)->orderBy('id')->get();
        $this->assertSame([true, false], [$holdings[0]->revoked_at !== null, $holdings[1]->revoked_at !== null], 'A new holding beside the one taken off.');
        $this->assertSame(GrantMethod::Import, $this->stored(CertificationGrant::class)->where('certification_holding_id', $holdings[1]->id)->sole()->method);
        $this->assertSame([$host->id], $this->instructorKeys($this->broughtSession($source, 'ev-1')));
    }

    public function test_a_dry_run_adds_no_host_to_a_classs_list(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));

        $run = $this->importFrom($source, dryRun: true);

        $this->assertSame(1, $run->madeCount, 'It reports the class a real run would bring.');
        $this->assertNull($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'), 'No certification is made for its teachers.');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $host->id)->count(), 'The host holds nothing.');
    }

    public function test_an_event_changed_here_and_one_canceled_here_are_left_and_counted_refused(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-changed', $start), self::sessionRecord('ev-canceled', $start));
        $this->importFrom($source);
        $repository = $this->app->make(SessionRepository::class);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($this->broughtSession($source, 'ev-changed'), [$this->people->person()]));
        $this->assertInstanceOf(Session::class, $repository->cancel($this->broughtSession($source, 'ev-canceled'), 'Canceled here.'));
        $before = [$this->broughtSession($source, 'ev-changed')->getAttributes(), $this->broughtSession($source, 'ev-canceled')->getAttributes()];
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-changed', $start->addDay(), [ImportFields::TITLE => 'Renamed at the source']), self::sessionRecord('ev-canceled', $start->addDay()));

        $run = $this->importFrom($source);

        $this->assertSame($before, [$this->broughtSession($source, 'ev-changed')->getAttributes(), $this->broughtSession($source, 'ev-canceled')->getAttributes()], 'Nothing of either is written.');
        $this->assertSame([2, 0], [$run->refusedCount, $run->changedCount]);
        $this->assertSame([['events', 'ev-changed', SessionImport::CHANGED_HERE, null], ['events', 'ev-canceled', SessionImport::CHANGED_HERE, null]], $this->differencesOf($run));
    }

    public function test_a_line_says_its_step_and_where_it_is_done(): void
    {
        $root = $this->rootArea();
        $source = $this->classSource();
        $program = $this->program();
        $start = $this->moment(5);
        $records = [
            self::sessionRecord('ev-draft', $start, [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => 'pe-nobody-'.$this->tail()]),
            self::sessionRecord('ev-no-place', $start, [ImportFields::PLACE => null]),
        ];
        $this->held->hold($source->name(), ...$records);

        $run = $this->importFrom($source);

        $draft = $this->entryOf($run, 'events', 'ev-draft', SessionImport::BROUGHT_AS_DRAFT);
        $session = $this->broughtSession($source, 'ev-draft');
        $this->assertSame([$program->name, SessionImport::NAME_AN_INSTRUCTOR, ImportStepPlace::Here, PluginReferenceType::Session, $session->public_id], [$draft->name, $draft->step, $draft->stepAt, $draft->recordType, $draft->record?->id->value]);
        $this->assertSame($start->getTimestamp(), $draft->at?->getTimestamp());
        $noPlace = $this->entryOf($run, 'events', 'ev-no-place', SessionImport::BROUGHT_AS_DRAFT);
        $held = $this->broughtSession($source, 'ev-no-place');
        $this->assertHeldInTheRootArea($held, $root);
        $this->assertSame([SessionImport::NAME_AN_INSTRUCTOR, ImportStepPlace::Here, $held->public_id], [$noPlace->step, $noPlace->stepAt, $noPlace->record?->id->value], 'A class with no host is brought as a draft in the root area.');

        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($session, 'Canceled here.'));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$records);
        $again = $this->importFrom($source);

        $canceled = $this->entryOf($again, 'events', 'ev-draft');
        $this->assertSame([SessionImport::CHANGED_HERE, SessionImport::NOTHING_TO_DO, null], [$canceled->reason, $canceled->step, $canceled->stepAt]);
        $this->assertContains(['field' => 'canceled', 'source' => 'live', 'here' => 'canceled'], $canceled->differences);
    }

    public function test_an_event_changed_here_names_its_title_its_start_and_the_session_and_lists_the_fields_that_differ(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-changed', $start));
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-changed');
        $teacher = $this->people->person();
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$teacher]));
        $moved = $start->addDay();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-changed', $moved));

        $run = $this->importFrom($source);

        $line = $this->entryOf($run, 'events', 'ev-changed');
        $iso = static fn (CarbonImmutable $at): string => $at->utc()->format('Y-m-d\TH:i:s\Z');
        $this->assertSame([self::titleOf('ev-changed'), $moved->getTimestamp(), PluginReferenceType::Session, $session->public_id], [$line->name, $line->at?->getTimestamp(), $line->recordType, $line->record?->id->value]);
        $this->assertSame([
            ['field' => 'startsAt', 'source' => $iso($moved), 'here' => $iso($start)],
            ['field' => 'endsAt', 'source' => $iso($moved->addHours(2)), 'here' => $iso($start->addHours(2))],
            ['field' => 'instructors', 'source' => null, 'here' => $teacher->display_name],
        ], $line->differences, 'Who teaches it here is named by its people, and the source, which names no host, by none.');
    }

    public function test_a_session_whose_kept_digest_differs_while_it_matches_the_source_is_not_listed_and_takes_the_next_change_at_the_source(): void
    {
        $source = $this->sessionSource();
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start));
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-1');
        $link = $this->links()->where('plugin_id', $source->recordId)->where('type', 'event')->where('source_reference', 'ev-1')->sole();
        $link->written_digest = hash('sha256', 'A digest of other words.');
        DB::transaction(static fn (): bool => $link->save());

        $same = $this->importFrom($source);

        $this->assertSame([0, 0, 1], [$same->refusedCount, $same->changedCount, $same->unchangedCount]);
        $this->assertSame([], $this->sessionDifferencesOf($same), 'Nothing differs from the source, so it is not listed as changed here.');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start->addDay()));

        $moved = $this->importFrom($source);

        $this->assertSame([0, 1], [$moved->refusedCount, $moved->changedCount]);
        $this->assertSame([$start->addDay()->getTimestamp(), SessionImport::MOVE_REASON], [$this->timesOf($session)[0], $this->stored(Session::class)->whereKey($session->id)->sole()->move_reason], 'The move at the source is applied.');
    }

    public function test_a_change_saved_here_while_the_run_reads_an_event_is_left_and_counted_refused(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        [, $reference] = $this->host($source, $program);
        [$other] = $this->host($source, $program);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-1');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start->addDay(), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));
        // The class's program is read after the run has read the event and before it writes: the admin saves another instructor there.
        $repository = $this->app->make(ProgramRepository::class);
        $instructors = $this->app->make(SessionInstructors::class);
        $saved = false;
        $this->swap(ProgramRepository::class, new readonly class($repository, static function () use (&$saved, $instructors, $session, $other): void {
            if (! $saved) {
                $saved = true;
                Assert::assertTrue($instructors->set($session, [$other]));
            }
        }, $program->id) implements ProgramRepository {

            /**
             * @param  ProgramRepository  $repository  The programs.
             * @param  \Closure(): void  $between  What an admin saves when the class's program is read by its key.
             * @param  int  $programKey  The class's program.
             */
            public function __construct(private ProgramRepository $repository, private \Closure $between, private int $programKey) {}

            /** The program of a public id, as the programs answer it. */
            #[\Override]
            public function find(string $programId): ?ProgramDetails
            {
                return $this->repository->find($programId);
            }

            /** The programs of some row keys, the admin's change saved first where the class's program alone is asked. */
            #[\Override]
            public function getByKeys(array $keys): array
            {
                if ($keys === [$this->programKey]) {
                    ($this->between)();
                }

                return $this->repository->getByKeys($keys);
            }

            /** The names of the programs in use, as the programs answer them. */
            #[\Override]
            public function listNamesInUse(): array
            {
                return $this->repository->listNamesInUse();
            }
        });

        $run = $this->importFrom($source);

        $this->assertTrue($saved);
        $this->assertSame([$other->id], $this->instructorKeys($session), 'What the admin saved stands.');
        $this->assertSame([$start->getTimestamp()], [$this->timesOf($session)[0]], 'The move at the source is not written.');
        $this->assertSame([1, 0], [$run->refusedCount, $run->changedCount]);
        $this->assertSame([['events', 'ev-1', SessionImport::CHANGED_HERE, null]], $this->sessionDifferencesOf($run));
    }

    public function test_an_instructor_merged_here_is_no_change_here_and_a_move_is_applied_while_one_removed_here_is(): void
    {
        $source = $this->sessionSource();
        $merged = $this->people->person();
        $first = 'pe-host-'.$this->tail();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($source->recordId ?? throw new \LogicException('A source installed is on record.'), ImportLinkType::Person, $first, $merged->id));
        [, $second] = $this->host($source);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-merged', $start, [ImportFields::instructorField(0) => $first]), self::sessionRecord('ev-removed', $start, [ImportFields::instructorField(0) => $second]));
        $this->importFrom($source);
        $kept = $this->people->person();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($this->broughtSession($source, 'ev-removed'), []));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-merged', $start->addDay(), [ImportFields::instructorField(0) => $first]), self::sessionRecord('ev-removed', $start->addDay(), [ImportFields::instructorField(0) => $second]));

        $run = $this->importFrom($source);

        $moved = $this->broughtSession($source, 'ev-merged');
        $this->assertSame([$start->addDay()->getTimestamp()], [$this->timesOf($moved)[0]], 'The move at the source is applied.');
        $this->assertSame([$kept->id], $this->instructorKeys($moved));
        $removed = $this->broughtSession($source, 'ev-removed');
        $this->assertSame([[$start->getTimestamp()], []], [[$this->timesOf($removed)[0]], $this->instructorKeys($removed)], 'Left as it was changed here.');
        $this->assertSame([1, 1], [$run->changedCount, $run->refusedCount]);
        $this->assertContains(['events', 'ev-removed', SessionImport::CHANGED_HERE, null], $this->sessionDifferencesOf($run));
        $this->assertNotContains(['events', 'ev-merged', SessionImport::CHANGED_HERE, null], $this->sessionDifferencesOf($run));
    }

    public function test_a_run_after_nothing_was_changed_here_writes_the_event_as_before_and_a_class_its_new_hosts(): void
    {
        $source = $this->sessionSource();
        $program = $this->program();
        [, $first] = $this->host($source, $program);
        [$second, $next] = $this->host($source, $program);
        $start = $this->moment(5);
        $this->held->hold($source->name(), self::sessionRecord('ev-general', $start), self::sessionRecord('ev-class', $start, [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $first, ImportFields::tagField(0) => 'Class Topic']));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-general', $start->addHours(3)), self::sessionRecord('ev-class', $start->addDay(), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $next, ImportFields::tagField(0) => 'Class Topic']));

        $run = $this->importFrom($source);

        $this->assertSame([2, 0], [$run->changedCount, $run->refusedCount]);
        $this->assertSame([$start->addHours(3)->getTimestamp(), SessionImport::MOVE_REASON], [$this->timesOf($this->broughtSession($source, 'ev-general'))[0], $this->broughtSession($source, 'ev-general')->move_reason]);
        $session = $this->broughtSession($source, 'ev-class');
        $this->assertSame([$second->id], $this->instructorKeys($session), 'Its hosts are set whole.');
        $this->assertSame(SessionImport::MOVE_REASON, $session->move_reason);

        $third = $this->importFrom($source);

        $this->assertSame([0, 2, 0], [$third->changedCount, $third->unchangedCount, $third->refusedCount], 'What the import wrote is not a change made here.');
    }

    public function test_the_host_of_an_imported_class_reads_its_roster_and_is_given_nothing_else_and_nobody_is_told(): void
    {
        $source = $this->classSource();
        $program = $this->program();
        [$host, $reference] = $this->host($source, $program);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $program->name, ImportFields::instructorField(0) => $reference]));
        $tables = ['hook_outbox', 'messages', 'jobs', 'session_listings'];
        $before = array_map($this->rows(...), $tables);
        $held = [$this->stored(RoleGrant::class)->where('person_id', $host->id)->count(), $this->stored(CertificationHolding::class)->where('person_id', $host->id)->count()];

        $this->importFrom($source);

        $after = array_map($this->rows(...), $tables);
        $session = $this->broughtSession($source, 'ev-1');
        $permissions = $this->app->make(PermissionFunction::class);
        $caller = $this->app->make(CallerFixture::class)->caller($host);
        $this->assertTrue($permissions->checkRecord($caller, [Permission::EventsRosterView, Permission::EventsRosterMineView], $session), 'The roster of the class they teach.');
        foreach ([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate] as $permission) {
            $this->assertNotTrue($permissions->checkRecord($caller, $permission, $session), $permission->value);
        }
        $this->assertSame($held, [$this->stored(RoleGrant::class)->where('person_id', $host->id)->count(), $this->stored(CertificationHolding::class)->where('person_id', $host->id)->count()], 'No role and no certification is given.');
        $this->assertSame($before, $after, 'No hook, no message, no notice queued and no listing.');
    }

    /**
     * A source of the test's own that reads people, memberships and sessions, and gives outlines, with the
     * tags that mark its events of type Event: by default the tag every session of {@see sessionRecord()} carries, so
     * its sessions are events of type Event.
     *
     * @param  list<string>  $eventTags  The tags that mark an event of type Event.
     */
    private function sessionSource(array $eventTags = [self::TOPIC]): InstalledPlugin
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        $this->markEventTags($source, $eventTags);

        return $source;
    }

    /**
     * A source as {@see sessionSource()} gives, no tag of which marks an event of type Event, so each event it gives
     * that carries a tag is a class.
     */
    private function classSource(): InstalledPlugin
    {
        return $this->sessionSource([]);
    }

    /**
     * A session as a source holds it in full: for everyone, both prices, a seat limit, a tag of its own,
     * two hours long from its start.
     *
     * @param  string  $externalId  The source's id.
     * @param  CarbonImmutable  $start  Its start.
     * @param  array<string, string|int|null>  $more  Fields that replace or add to these.
     */
    private static function sessionRecord(string $externalId, CarbonImmutable $start, array $more = []): ImportedRecord
    {
        $fields = [
            ImportFields::TITLE => self::titleOf($externalId),
            ImportFields::DESCRIPTION => 'A sample description.',
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => 1500,
            ImportFields::NONMEMBER_PRICE => 2500,
            ImportFields::SEAT_LIMIT => 12,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => self::TOPIC,
        ];

        return new ImportedRecord(ImportType::Events, $externalId, array_filter([...$fields, ...$more], static fn (string|int|null $value): bool => $value !== null));
    }

    /**
     * The title a session of the source has unless a test gives it another, the test's own.
     *
     * @param  string  $externalId  The source's id for it.
     */
    private static function titleOf(string $externalId): string
    {
        return 'Sample Session '.$externalId.' '.self::$own;
    }

    /**
     * A program for everyone with both prices, no materials fee and a seat limit.
     *
     * @param  int  $memberPrice  Its member's price, in minor units.
     * @param  int  $nonmemberPrice  Its nonmember's price, in minor units.
     * @param  int  $seats  Its seats.
     */
    private function program(int $memberPrice = 1500, int $nonmemberPrice = 2500, int $seats = 12): Program
    {
        return $this->app->make(ProgramFixture::class)->withTwoPrices($memberPrice, $nonmemberPrice, 0, $seats);
    }

    /**
     * A person here who signs in, linked to a source's person, and put on a program's list of instructors
     * where one is given.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  ?Program  $program  The program whose list they are put on; null for none.
     * @return array{0: Person, 1: string} The person, and the source's id for them.
     */
    private function host(InstalledPlugin $source, ?Program $program = null): array
    {
        $person = $this->people->withSignIn();
        $reference = 'pe-host-'.$this->tail();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($source->recordId ?? throw new \LogicException('A source installed is on record.'), ImportLinkType::Person, $reference, $person->id));
        if ($program !== null) {
            $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $person));
        }

        return [$person, $reference];
    }

    /**
     * An open request for a program, asked by a member of its own.
     *
     * @param  Program  $program  The program.
     */
    private function waitingOn(Program $program): SessionRequest
    {
        $asked = $this->app->make(SessionRequests::class)->request($this->people->person(), new SessionRequestAsk($program->public_id, null, null, [], []), null);
        $this->assertInstanceOf(SessionRequest::class, $asked);

        return $asked;
    }

    /**
     * How many notices that a session of its program is scheduled were queued for a request.
     *
     * @param  SessionRequest  $request  The request.
     */
    private function scheduledNotices(SessionRequest $request): int
    {
        return DB::table('jobs')->where('payload', 'like', '%SendSessionRequestNotice%')->where('payload', 'like', '%'.$request->public_id.'%')->count();
    }

    /**
     * The differences a run listed of sessions, each type, reference, reason and person.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<array{0: string, 1: string, 2: string, 3: ?int}>
     */
    private function sessionDifferencesOf(ImportRunRecord $run): array
    {
        return array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === 'events'));
    }

    /**
     * The row keys of the people who teach a session, in the order they were named.
     *
     * @param  Session  $session  The session.
     * @return list<int>
     */
    private function instructorKeys(Session $session): array
    {
        return array_map(static fn (Person $person): int => $person->id, $this->app->make(SessionInstructors::class)->of([$session])[$session->id] ?? []);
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
     * The root area of the run's database, as the import reads it: the first area at the top not retired, one
     * of the test's own made where there is none.
     */
    private function rootArea(): Area
    {
        $top = fn (): ?Area => $this->stored(Area::class)->whereNull('parent_id')->whereNull('retired_at')->orderBy('id')->first();
        if ($top() === null) {
            $this->app->make(AreaFixture::class)->area('Top');
        }

        return $top() ?? throw new \LogicException('An area at the top was made.');
    }

    /**
     * Assert that a session is held in the root area for its whole span: in an area, booking that one area alone, with no part times (EVT-25).
     *
     * @param  Session  $session  The session.
     * @param  Area  $root  The root area.
     */
    private function assertHeldInTheRootArea(Session $session, Area $root): void
    {
        $this->assertSame(SessionPlaceType::Area, $this->stored(Session::class)->whereKey($session->id)->sole()->place_type);
        $booked = $this->stored(SessionArea::class)->where('session_id', $session->id)->get()->all();
        $this->assertSame([[$root->id, null, null]], array_map(static fn (SessionArea $row): array => [$row->area_id, $row->starts_at, $row->ends_at], $booked), 'One area, the root area, for the whole session.');
    }

    /**
     * The session a source's record was brought as.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for it.
     */
    private function broughtSession(InstalledPlugin $source, string $externalId): Session
    {
        $link = $this->links()->where('plugin_id', $source->recordId)->where('type', 'event')->where('source_reference', $externalId)->sole();

        return $this->stored(Session::class)->whereKey($link->session_id)->sole();
    }

    /**
     * The jobs pushed to run the listener that cancels the registrations of a canceled session, for one session.
     *
     * @param  Session  $session  The session.
     * @return list<RunHookListener>
     */
    private function cancelJobsOf(Session $session): array
    {
        $jobs = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%RunHookListener%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [RunHookListener::class, HookAnnouncement::class, PublicId::class, HookName::class, \DateTimeImmutable::class]]) : null;
            if ($job instanceof RunHookListener && $job->listener === CancelRegistrationsOfCanceledSession::class && ($job->hook->ids['sessionId'] ?? null) === $session->public_id) {
                $jobs[] = $job;
            }
        }

        return $jobs;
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
    private function categories(): Categories
    {
        return $this->app->make(Categories::class);
    }

    /**
     * The names of a session's categories, its program's, in order.
     *
     * @param  Session  $session  The session.
     * @return list<string>
     */
    private function categoryNames(Session $session): array
    {
        return array_values(array_map(strval(...), $this->stored(Category::class)->whereIn('id', $this->stored(ProgramCategory::class)->where('program_id', $session->program_id)->select('category_id'))->orderBy('name')->pluck('name')->all()));
    }

    /**
     * The program a session is of.
     *
     * @param  Session  $session  The session.
     */
    private function programOf(Session $session): Program
    {
        return $this->stored(Program::class)->whereKey($session->program_id)->sole();
    }

    /**
     * A session's start and end as stored, each as a moment.
     *
     * @param  Session  $session  The session.
     * @return array{0: int, 1: int}
     */
    private function timesOf(Session $session): array
    {
        $stored = $this->stored(Session::class)->whereKey($session->id)->sole();

        return [$stored->starts_at->getTimestamp(), $stored->ends_at->getTimestamp()];
    }

    /**
     * Every request of sessions a source was asked.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return list<ImportRequest>
     */
    private function sessionRequests(InstalledPlugin $source): array
    {
        return array_values(array_map(static fn (array $one): ImportRequest => $one[0], array_filter($this->held->requestsOf($source->name()), static fn (array $one): bool => $one[0]->type === ImportType::Events)));
    }

    /**
     * Run an import, with the source's ids of the sessions it read in full, in order, and of those it listed
     * not placed.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return array{0: list<string>, 1: list<string>, 2: ImportRunRecord}
     */
    private function runReadingSessions(InstalledPlugin $source): array
    {
        $this->held->forgetRequests($source->name());
        $run = $this->importFrom($source);
        $read = array_merge(...array_map(static fn (ImportRequest $request): array => $request->onlyRecords ?? [], $this->fullSessionReads($source)));
        $unplaced = array_values(array_map(static fn (UnplacedEntry $entry): string => $entry->sourceReference, array_filter($this->notPlacedOf($run), static fn (UnplacedEntry $entry): bool => $entry->type === 'events')));

        return [$read, $unplaced, $run];
    }

    /**
     * Every request of sessions in full a source was asked.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return list<ImportRequest>
     */
    private function fullSessionReads(InstalledPlugin $source): array
    {
        return array_values(array_filter($this->sessionRequests($source), static fn (ImportRequest $request): bool => ! $request->outline));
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
     * The first pricing level a session offers, its program's: its member's and nonmember's prices, in minor units.
     *
     * @param  Session  $session  The session.
     * @return list<?int>
     */
    private function levelPrices(Session $session): array
    {
        $level = DB::table('pricing_levels')->where('program_id', $session->program_id)->whereNull('retired_at')->orderBy('position')->first(['member_price_amount', 'nonmember_price_amount']);

        return [$level?->member_price_amount, $level?->nonmember_price_amount];
    }
}
