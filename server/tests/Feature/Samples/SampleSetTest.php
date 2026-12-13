<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Contracts\Events\CourseInstructorList;
use App\Contracts\Events\TimedClasses;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NoShows\NoShows;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Certifications\GrantMethod;
use App\Enums\CredentialType;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventState;
use App\Enums\Items\UnitState;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\People\ContactPointType;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Enums\SignIn\SignInFactor;
use App\Models\Announcements\Announcement;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Models\Items\Item;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Models\Requirements\Requirement;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Services\Access\PlaceRequirements;
use App\Services\Areas\Areas;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationRequirements;
use App\Services\Courses\CourseCertifications;
use App\Services\Events\EventLists;
use App\Services\Events\EventRepository;
use App\Services\Items\UnitStates;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Referrals\ReferralStatusService;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Services\ShadowBilling\ShadowComparison;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessResult;
use App\Support\Access\AccessWords;
use App\Support\Access\PlaceRequirement;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Areas\AreaChain;
use App\Support\Areas\AreaChange;
use App\Support\Audit\Actor;
use App\Support\Events\CalendarFilter;
use App\Support\Events\MeetingSpan;
use App\Support\Refusal;
use App\Support\Requirements\JoinedRequirement;
use App\Support\System\SystemSettings;
use App\Support\Tasks\TaskDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\AccessCheckFixture;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\SampleAdminFixture;
use Database\Fixtures\Samples\AreaSamples;
use Database\Fixtures\Samples\CertificationSamples;
use Database\Fixtures\Samples\DoorSamples;
use Database\Fixtures\Samples\EventPlan;
use Database\Fixtures\Samples\IncludedSourceSamples;
use Database\Fixtures\Samples\NoShowSamples;
use Database\Fixtures\Samples\OrganizationSamples;
use Database\Fixtures\Samples\ReferralSamples;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SampleAreas;
use Database\Fixtures\Samples\SamplePerson;
use Database\Fixtures\Samples\SampleRequirements;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\Samples\SampleSize;
use Database\Fixtures\Samples\ShadowBillingSamples;
use Database\Fixtures\SettingFixture;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Tests\ApiTestCase;

/**
 * The sample set of a development site, as `mh db load-samples` loads it in a test run: the small set,
 * fifteen people, eight weeks of money, and events from four weeks back to four ahead.
 *
 * A load makes each chapter, and a second load on the same day adds no row to any table; a load a week
 * on adds only events and paid days. The organization's settings, which the tests of a run share, are
 * left as they are by the small set; set by the chapter, a value an admin set is left and a setting the
 * server does not declare is never written. A visitor's calendar holds the nights and public events to simply come to, the
 * classes with two prices, and nothing for members, no private booking and no draft; the sample member
 * sees the members' classes at the member's price; a role and a certification include units of the storage
 * items; the orientation course shows its instructors the members who have not completed it, grants the
 * orientation, and its instructor certification carries the steps of onboarding within it, held by a member
 * who holds no role; an admin's list holds past, moved, canceled, draft and
 * private events. The standings are the ones the set says, worked out by the server. No two events meet in
 * one area, every address is under example.org, and every number is in the range kept for fiction.
 *
 * The task lists an admin opens hold the work the set leaves (docs/design.md QUE-1 to QUE-4): a locker given
 * two months ago and never paid for again in Expired services, a bounced address in Unreachable, a payment
 * kept awaiting a decision in Payments with no member, the sample instructor's offer in Offers to teach, a
 * sample member's application in Instructor applications, two keys that never called in Gone quiet, and two
 * runs of wrong passwords in Security events; a load over an older load whose rooms are not there makes
 * them and goes on. Every certification the set names is there (docs/design.md CERT-1, CERT-6, OPS-37): the
 * site and the building mark the orientation as required, so it is required to enter, and the site lists
 * the liability waiver and the ID check, which the building asks from it; the machines list their own, the
 * jointer class requires the wood shop safety that the woodshop safety class grants, the bench people answer
 * at the bench reader's place as their standing says, and a member without the orientation is refused as
 * not certified until it is granted. The orientation's own list asks the access card alone, every holder of
 * it meets its joined list, the site's among it, a member not yet oriented has no ID check, and a second
 * load adds nothing to any of it (CERT-15).
 *
 * The tests that take seconds are {@see SampleSetAgainTest}.
 */
final class SampleSetTest extends SampleSetTestCase
{
    /** The two settings of the public pages' words, which another part declares. */
    private const array PUBLIC_LINES = ['organizationHeadline', 'organizationIntroduction'];

    public function test_the_referrals_of_the_set_stand_each_way(): void
    {
        $statuses = [];
        foreach (ReferralSamples::JOINERS as $joiner) {
            $referred = DB::table('people')->where('legal_name', $joiner['firstName'].' '.SampleSetWords::FAMILY_NAME)->value('id');
            $referral = (new Referral)->newQuery()->where('referred_person_id', $referred)->sole();
            $view = $this->app->make(ReferralStatusService::class)->of([$referral])[$referral->id];
            $statuses[$joiner['firstName']] = [$view->status->value, $view->detail?->value, $view->reward?->type->value];
        }

        $this->assertSame([
            'Tamsin' => ['pending', null, null],
            'Ulric' => ['rewarded', null, 'freeMonths'],
            'Vesna' => ['rewarded', null, 'credit'],
            'Wynn' => ['noReward', 'refunded', null],
            'Zev' => ['noReward', 'samePlan', null],
            'Xanthe' => ['rewarded', null, 'freeMonths'],
            'Yorick' => ['rewarded', null, 'freeMonths'],
        ], $statuses);
    }

    public function test_a_load_makes_each_chapter_and_a_second_load_on_the_same_day_adds_no_row(): void
    {
        $before = $this->counts();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertSame($before, $this->counts(), 'The second load adds nothing.');
        $this->assertStringContainsString('The sample set loaded in', $output);
        $this->assertStringContainsString('Ada Sample (ada.sample@example.org)', $output);
        $this->assertStringContainsString('sign in with the password '.SamplePerson::SIGN_IN_PASSWORD.'.', $output);
        foreach ([...array_values(SampleSetWords::EVENT_AREAS), ...array_values(SampleSetWords::CATEGORIES)] as $name) {
            $this->assertTrue(DB::table('areas')->where('name', $name)->whereNull('retired_at')->exists() || DB::table('event_categories')->where('name', $name)->exists(), $name);
        }
        $this->assertSame(1, DB::table('areas')->where('name', SampleSetWords::RETIRED_AREA)->whereNotNull('retired_at')->count());
        $building = DB::table('areas')->where('name', SampleSetWords::BUILDING)->value('id');
        foreach (SampleSetWords::EVENT_AREAS as $name) {
            $this->assertTrue($name === SampleSetWords::BUILDING || DB::table('areas')->where('name', $name)->value('parent_id') === $building, "{$name} is inside the building.");
        }
        // Every meeting of an event in areas names one, and two classes name two, each for a part (EVT-25).
        $this->assertSame(0, DB::table('event_meetings')->join('events', 'events.id', '=', 'event_meetings.event_id')->where('events.place_type', 'area')
            ->whereNotExists(static fn (Builder $named): Builder => $named->selectRaw('1')->from('event_meeting_areas')->whereColumn('event_meeting_areas.event_meeting_id', 'event_meetings.id'))->count());
        $this->assertGreaterThan(0, DB::table('event_meeting_areas')->whereNotNull('starts_at')->where('position', 2)->count());
        $this->assertSame(count(SampleSetWords::COURSES), DB::table('courses')->whereIn('name', array_column(SampleSetWords::COURSES, 0))->count());
        $this->assertSame(count(SampleSetWords::PLANS), DB::table('plans')->whereIn('name', array_column(SampleSetWords::PLANS, 0))->count());
        foreach (SampleSetWords::PLANS as [$name, , , , $description]) {
            $this->assertSame($description, DB::table('plans')->where('name', $name)->value('description'), "{$name} says what it is.");
        }
        $this->assertSame(15 + count(ShadowBillingSamples::PROFILES) + count(ReferralSamples::JOINERS), DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', 'like', '%.sample@example.org')->count());
        $titles = array_column(SampleSetWords::EVENTS, 'title');
        $this->assertGreaterThan(60, DB::table('events')->leftJoin('courses', 'courses.id', '=', 'events.course_id')
            ->where(static fn (Builder $named): Builder => $named->whereIn('events.title', $titles)->orWhereIn('courses.name', $titles))->count());
        // Each item is there by its name: the set takes an item of that name as its own.
        $this->assertSame(count(SampleSetWords::ITEMS), DB::table('items')->whereIn('name', array_column(SampleSetWords::ITEMS, 0))->distinct()->count('name'));
        $donations = DB::table('items')->whereIn('name', array_column(SampleSetWords::DONATIONS, 0))->where('donation', true)->where('taken_by', 'anyone')->pluck('id')->all();
        $this->assertCount(count(SampleSetWords::DONATIONS), $donations, 'Each donation is there, anyone may give to it, once.');
        $this->assertTrue(DB::table('item_prices')->whereIn('item_id', $donations)->whereNull('price_amount')->exists(), 'A donation is given at an amount the giver chooses.');
        $this->assertTrue(DB::table('item_prices')->whereIn('item_id', $donations)->where('term', 'once')->whereNotNull('price_amount')->exists(), 'An item is paid once at a set amount.');
        $snacks = DB::table('items')->where('name', 'Snacks for the space')->sole()->id;
        $this->assertSame([100, 150, 200, 500], DB::table('item_prices')->where('item_id', $snacks)->where('term', 'once')->where('offered', true)->orderBy('price_amount')->pluck('price_amount')->all(), 'Snacks is one donation with a price for each small amount.');
        $soldOnce = DB::table('items')->whereIn('name', array_column(SampleSetWords::SOLD_ONCE, 0))->where('donation', false)->where('numbered', false)->where('taken_by', 'membersInGoodStanding')->pluck('id')->all();
        $this->assertCount(count(SampleSetWords::SOLD_ONCE), $soldOnce, 'Each item sold once is there, for members in good standing.');
        $this->assertSame(count($soldOnce), DB::table('item_prices')->whereIn('item_id', $soldOnce)->where('term', 'once')->whereNotNull('price_amount')->count(), 'An item that is no donation is sold once at a set amount.');
        $this->assertSame(2, DB::table('documents')->join('document_versions', 'document_versions.document_id', '=', 'documents.id')->where('documents.signing', true)->where('document_versions.number', 1)
            ->whereIn('document_versions.body', array_column(SampleSetWords::AGREEMENTS, 1))->count(), 'The two agreements are documents that must be signed, made once.');
        $this->assertGreaterThanOrEqual(2, DB::table('invoices')->where('payer_person_id', $this->person('Ada')->id)->count(), 'Eight weeks of dues are behind the sample member.');
    }

    public function test_the_members_trained_on_the_bench_tools_have_ended_sessions_there_and_nobody_else_has_one(): void
    {
        $trained = [];
        foreach (array_keys(CertificationSamples::TRAINED) as $number) {
            $sample = array_values(array_filter(SampleRoster::people(), static fn (SamplePerson $one): bool => $one->number === $number))[0];
            $trained[] = (int) DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', $sample->email())->value('person_id');
        }
        $sessions = DB::table('tool_sessions')->get()->all();

        $this->assertNotEmpty($sessions);
        $this->assertSame($trained, array_values(array_intersect($trained, array_column($sessions, 'person_id'))), 'Each trained member has a session.');
        $this->assertSame([], array_values(array_diff(array_column($sessions, 'person_id'), $trained)), 'Nobody else does.');
        $this->assertSame(0, DB::table('tool_sessions')->whereNull('ended_at')->whereNull('end_reason')->where('ends_by', '>', now())->count(), 'None is open.');
    }

    public function test_the_announcements_load_twice_into_one_of_each_standing_and_shown_each_way(): void
    {
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);

        $made = (new Announcement)->newQuery()->whereIn('title', ['Spring cleanup day', 'Holiday hours', 'Laser cutter back in service', 'Wood shop closed Saturday', 'Open house next month'])->get()->all();
        $statuses = [];
        foreach ($made as $announcement) {
            // Where each stood when the load made it, so a load of another test, its clock moved, changes nothing here.
            $statuses[$announcement->title] = [$announcement->status($announcement->created_at)->value, $announcement->retired_at !== null, $announcement->website_visibility->value, $announcement->broadcast_id];
        }
        ksort($statuses);

        $this->assertSame([
            'Holiday hours' => ['ended', true, 'everyone', null],
            'Laser cutter back in service' => ['current', false, 'signedIn', null],
            'Open house next month' => ['scheduled', false, 'everyone', null],
            'Spring cleanup day' => ['ended', false, 'signedIn', null],
            'Wood shop closed Saturday' => ['current', false, 'everyone', null],
        ], $statuses, 'One of each, each once, and none sent.');
    }

    public function test_the_mailing_lists_of_both_types_are_there_and_every_broadcast_is_a_draft_whose_send_nobody_ordered(): void
    {
        $lists = DB::table('mailing_lists')->whereIn('name', ['Members', 'Laser cutter holders', 'Instructors', 'Front desk', 'Newsletter', 'Class announcements', 'Old announcements', 'Imported announcements'])
            ->get(['id', 'name', 'type', 'people_set', 'open_to_public', 'in_charge', 'retired_at'])->keyBy('name')->all();
        $sets = array_map(static fn (object $list): ?string => $list->people_set, $lists);
        ksort($sets);

        $this->assertSame(['Class announcements' => null, 'Front desk' => 'roleHolders', 'Imported announcements' => null, 'Instructors' => 'instructors', 'Laser cutter holders' => 'certificationHolders', 'Members' => 'goodStandingOrGrace', 'Newsletter' => null, 'Old announcements' => null], ApiTestCase::withoutTags($sets));
        foreach (['Newsletter', 'Class announcements'] as $name) {
            $this->assertTrue((bool) $lists[$name]->open_to_public, "{$name} is open to the public.");
            $this->assertSame(12, DB::table('list_subscriptions')->where('mailing_list_id', $lists[$name]->id)->where('way', 'confirmed')->count(), "{$name} has a dozen confirmed addresses.");
        }
        $this->assertNotNull($lists['Old announcements']->retired_at);
        $this->assertSame('source', $lists['Imported announcements']->in_charge);
        $broadcasts = DB::table('broadcasts')->whereIn('name', ['Monthly newsletter', 'Workshop closed Saturday', 'New classes on the calendar'])->get(['id', 'send_at', 'started_at', 'by_text', 'short_body'])->all();
        $this->assertCount(3, $broadcasts);
        $this->assertSame([], array_filter($broadcasts, static fn (object $broadcast): bool => $broadcast->send_at !== null || $broadcast->started_at !== null), 'No send is ordered.');
        $this->assertSame(0, DB::table('messages')->whereIn('broadcast_id', array_column($broadcasts, 'id'))->count(), 'Nothing is sent, a test included.');
        $this->assertSame(1, count(array_filter($broadcasts, static fn (object $broadcast): bool => (bool) $broadcast->by_text)), 'One goes by text as well.');
        $this->assertSame(1, count(array_filter($broadcasts, static fn (object $broadcast): bool => $broadcast->short_body === null)), 'One has only its long version.');
    }

    public function test_shadow_billing_beside_the_import_source_shows_each_difference_a_development_site_can_show(): void
    {
        $people = array_map(fn (string $name): int => $this->person($name)->id, array_keys(ShadowBillingSamples::PROFILES));
        $differences = [];
        foreach ($this->app->make(ShadowComparison::class)->compare() as $charge) {
            if (in_array($charge->payerKey, $people, true)) {
                foreach ($charge->differences as $difference) {
                    $differences[$difference->value] = true;
                }
            }
        }
        ksort($differences);

        $this->assertSame(['amount', 'day', 'notExpected', 'tax'], array_keys($differences));
        $this->assertGreaterThan(0, DB::table('shadow_charges')->whereIn('payer_person_id', $people)->count());
    }

    public function test_the_pallets_have_a_unit_in_each_state_and_members_wait_for_one(): void
    {
        $item = (new Item)->newQuery()->where('name', SampleSetWords::ITEMS['pallets'][0])->first();
        $this->assertNotNull($item);

        $counts = $this->app->make(UnitStates::class)->countsOf([$item])[$item->id] ?? [];
        foreach (UnitState::cases() as $state) {
            $this->assertGreaterThan(0, $counts[$state->value] ?? 0, "A pallet stands {$state->value} on the units board.");
        }
        $this->assertSame(1, DB::table('item_units')->where('item_id', $item->id)->where('location', SampleSetWords::SECOND_PALLET_PLACE)->whereNotNull('retired_at')->count(), 'One pallet at the second place is out of use.');
        $waiting = DB::table('item_waitlist_entries')->where('item_id', $item->id)->whereNull('ended_at')->count();
        $this->assertGreaterThanOrEqual(2, $waiting, 'Members wait for a pallet, as many as the set has left over, up to three.');
        $this->assertLessThanOrEqual(3, $waiting);
    }

    public function test_the_shop_steward_role_includes_two_totes_and_an_instructor_certification_one_locker(): void
    {
        $rows = static fn (string $item): Builder => DB::table('item_included_units')->join('items', 'items.id', '=', 'item_included_units.item_id')->where('items.name', SampleSetWords::ITEMS[$item][0])->where('item_included_units.offered', true);
        $steward = $rows('totes')->join('roles', 'roles.id', '=', 'item_included_units.role_id')->where('roles.name', IncludedSourceSamples::STEWARD_ROLE)->first(['roles.id', 'item_included_units.units']);
        $instructor = $rows('lockers')->join('courses', 'courses.instructor_certification_id', '=', 'item_included_units.certification_id')->first(['item_included_units.units']);

        $this->assertNotNull($steward);
        $this->assertSame(2, $steward->units);
        $this->assertTrue(DB::table('role_grants')->where('role_id', $steward->id)->whereNotNull('limit_type')->exists(), 'A sample member holds it for one area.');
        $this->assertNotNull($instructor, 'A course\'s instructor certification includes a locker.');
        $this->assertSame(1, $instructor->units);
    }

    public function test_the_table_saw_carries_a_procedure_its_steward_wrote_and_the_woodshop_safety_course_a_handout_and_two_links(): void
    {
        $certification = DB::table('certifications')->where('name', 'Table saw')->whereNull('retired_at')->sole();
        $procedure = DB::table('certification_documents')->join('documents', 'documents.id', '=', 'certification_documents.document_id')->where('certification_documents.certification_id', $certification->id)->sole(['documents.*']);
        $steward = DB::table('role_grants')->join('roles', 'roles.id', '=', 'role_grants.role_id')->where('roles.name', IncludedSourceSamples::STEWARD_ROLE)->value('role_grants.person_id');
        $course = DB::table('courses')->where('name', SampleSetWords::COURSES['woodshopSafety'][0])->value('id');
        $carried = DB::table('course_documents')->join('document_versions', 'document_versions.document_id', '=', 'course_documents.document_id')->where('course_id', $course)->orderBy('course_documents.position')->pluck('document_versions.body_format')->all();

        $this->assertSame($steward, DB::table('document_versions')->where('document_id', $procedure->id)->where('number', 1)->value('made_by_person_id'), 'The Shop steward wrote it.');
        $this->assertSame(['certificationHolders', false, false], [$procedure->audience_set, $procedure->in_menu, $procedure->signing]);
        $this->assertSame(['markdown', 'link', 'link'], $carried, 'The woodshop safety course carries a handout, then two links.');
    }

    public function test_the_orientation_course_shows_its_instructors_the_members_not_completed_lists_their_fields_and_a_member_with_no_role_guides_it(): void
    {
        $course = DB::table('courses')->where('name', SampleSetWords::COURSES[CertificationSamples::ORIENTATION_COURSE][0])->sole();
        $certification = DB::table('certifications')->where('id', $course->instructor_certification_id)->sole();
        $guide = $this->person(SampleRoster::people()[CertificationSamples::GUIDE]->firstName);

        $this->assertSame(['notCompleted', 'onboarding'], [$course->roster_scope, $course->roster_type]);
        $this->assertSame([CertificationSamples::CERTIFICATIONS['orientation'][0]], DB::table('certifications')->where('course_id', $course->id)->pluck('name')->all(), 'It grants the orientation.');
        $this->assertEqualsCanonicalizing(['certifications.certification.view', 'certifications.certificationHolding.view', 'certifications.certificationHolding.create', 'members.courseField.edit', 'members.identityCheck.create', 'members.identityCheck.view'], DB::table('certification_permissions')->where('certification_id', $certification->id)->pluck('permission')->all());
        $this->assertSame(['privatePhoto', 'dateOfBirth', 'emergencyContact'], DB::table('course_editable_fields')->where('course_id', $course->id)->orderBy('position')->pluck('field')->all(), 'Its instructors take the private photo and confirm the date of birth and the emergency contact.');
        $this->assertSame('course', $certification->permissions_within);
        $this->assertTrue(DB::table('certification_holdings')->where('certification_id', $certification->id)->where('person_id', $guide->id)->whereNull('revoked_at')->exists(), 'The guide is one of its instructors.');
        $this->assertSame(0, DB::table('role_grants')->where('person_id', $guide->id)->count(), 'The guide holds no role.');
    }

    public function test_three_doors_take_the_access_card_and_the_machine_shops_door_requires_a_certification_granted_by_no_course_beside_the_one_its_lathe_course_grants(): void
    {
        foreach (SampleSetWords::DOORS as $areaName => $name) {
            $door = (new Hardware)->newQuery()->where('type', HardwareType::Reader->value)->where('name', $name)->sole();
            $this->assertSame(DB::table('areas')->where('name', $areaName)->whereNull('retired_at')->value('id'), $door->area_id, "{$name} is at {$areaName}.");
            $this->assertSame([AccessCredentialType::AccessCard], $door->credentialTypes(), "{$name} takes the access card.");
            $this->assertSame(0, DB::table('integration_keys')->where('hardware_id', $door->id)->count(), "{$name} is not set up.");
        }
        $shop = DB::table('areas')->where('name', SampleSetWords::EVENT_AREAS['machineShop'])->whereNull('retired_at')->value('id');
        $access = DB::table('certifications')->where('name', SampleSetWords::MACHINE_SHOP_ACCESS[0])->whereNull('retired_at')->sole();
        $lathe = DB::table('certifications')->where('name', CertificationSamples::CERTIFICATIONS['metalLathe'][0])->whereNull('retired_at')->sole();

        $this->assertSame([[$access->id, true]], DB::table('area_certifications')->where('area_id', $shop)->get()->map(static fn (object $row): array => [$row->certification_id, $row->required])->all(), 'The machine shop requires its own certification.');
        $this->assertNull($access->course_id, 'No course grants it.');
        $this->assertSame(DB::table('courses')->where('name', SampleSetWords::COURSES['lathe101'][0])->value('id'), $lathe->course_id, 'The lathe course grants the metal lathe on completion.');
        $holders = DB::table('certification_holdings')->where('certification_id', $access->id)->whereNull('revoked_at')->count();
        $this->assertTrue($holders >= 1 && $holders <= DoorSamples::MACHINE_SHOP_HOLDERS, "A few members hold it, not {$holders}.");
    }

    public function test_a_value_an_admin_set_is_left_and_a_setting_nobody_declares_is_never_written(): void
    {
        $settings = $this->app->make(SettingsStore::class);
        DB::beginTransaction();
        try {
            $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(SystemSettings::ORGANIZATION_NAME, 'A workshop of our own'));
            $this->asSystem(fn (): int => $this->app->make(OrganizationSamples::class)->settings());

            foreach ([SystemSettings::ORGANIZATION_NAME => 'A workshop of our own', SystemSettings::ORGANIZATION_TIME_ZONE => null, SystemSettings::ORGANIZATION_CURRENCY => null] as $name => $kept) {
                $declaration = $settings->declared($name);
                $this->assertNotNull($declaration);
                $this->assertTrue($settings->view($declaration)->isSet, "{$name} holds a value.");
                if ($kept !== null) {
                    $this->assertSame($kept, $settings->view($declaration)->value, 'The value an admin set is left.');
                }
            }
            $this->assertSame(0, $this->asSystem(fn (): int => $this->app->make(OrganizationSamples::class)->settings()), 'A second time sets nothing.');
            $this->assertSame(1, DB::table('settings')->where('name', SystemSettings::ORGANIZATION_NAME)->count(), 'The settings are read where they are stored.');
            foreach (self::PUBLIC_LINES as $name) {
                if ($settings->declared($name) === null) {
                    $this->assertSame(0, DB::table('settings')->where('name', $name)->count(), "{$name} is not declared here, so it is not written.");
                }
            }
        } finally {
            DB::rollBack();
            $this->app->make(StoredSettings::class)->refresh();
        }
    }

    public function test_the_set_writes_the_headline_and_the_line_under_it_and_anyone_reads_them(): void
    {
        DB::beginTransaction();
        try {
            $this->assertGreaterThanOrEqual(2, $this->asSystem(fn (): int => $this->app->make(OrganizationSamples::class)->settings()), 'The two lines are set where none was stored.');
            $this->app->make(StoredSettings::class)->refresh();

            $response = $this->callOperation('GET', '/api/v1/organization')->assertStatus(200);
            $this->assertSame(SampleSetWords::PUBLIC_LINES[SystemSettings::ORGANIZATION_HEADLINE], $response->json('headline'));
            $this->assertSame(SampleSetWords::PUBLIC_LINES[SystemSettings::ORGANIZATION_INTRODUCTION], $response->json('introduction'));
            $this->assertSame(0, $this->asSystem(fn (): int => $this->app->make(OrganizationSamples::class)->settings()), 'A second time sets nothing.');
        } finally {
            DB::rollBack();
            $this->app->make(StoredSettings::class)->refresh();
        }
    }

    public function test_the_set_writes_three_lines_of_reasons_to_join_and_anyone_reads_them(): void
    {
        DB::beginTransaction();
        try {
            $this->asSystem(fn (): int => $this->app->make(OrganizationSamples::class)->settings());
            $this->app->make(StoredSettings::class)->refresh();

            $reasons = $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->json('reasonsToJoin');
            $this->assertSame(SampleSetWords::REASONS_TO_JOIN, $reasons);
            $this->assertCount(3, explode("\n", SampleSetWords::REASONS_TO_JOIN));
        } finally {
            DB::rollBack();
            $this->app->make(StoredSettings::class)->refresh();
        }
    }

    public function test_the_set_writes_three_lines_about_teaching_and_anyone_reads_them(): void
    {
        DB::beginTransaction();
        try {
            $this->asSystem(fn (): int => $this->app->make(OrganizationSamples::class)->settings());
            $this->app->make(StoredSettings::class)->refresh();

            $about = $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->json('aboutTeaching');
            $this->assertSame(SampleSetWords::ABOUT_TEACHING, $about);
            $this->assertCount(3, explode("\n", SampleSetWords::ABOUT_TEACHING));
        } finally {
            DB::rollBack();
            $this->app->make(StoredSettings::class)->refresh();
        }
    }

    public function test_a_visitor_sees_the_nights_to_come_to_the_classes_with_two_prices_and_the_members_classes_short_and_nothing_private_or_draft(): void
    {
        $items = $this->calendar([]);
        $titles = array_unique(array_column($items, 'title'));

        $openNight = SampleSetWords::EVENTS['openMakeNight']['title'];
        $twoPrices = SampleSetWords::EVENTS['woodshopSafety']['title'];
        $this->assertContains($openNight, $titles);
        $this->assertContains($twoPrices, $titles);
        $short = 0;
        foreach ($items as $item) {
            $this->assertContains($item['whoCanCome']['audience'], ['everyone', 'members'], $item['title']);
            if ($item['whoCanCome']['audience'] === 'members') {
                $this->assertSame(['id', 'etag', 'title', 'whoCanCome', 'meetings', 'whole', 'over'], array_values(array_diff(array_keys($item), ['cancellation', 'move', 'course'])), $item['title']);
                $this->assertFalse($item['whole']);
                $short++;

                continue;
            }
            if ($item['title'] === $openNight) {
                $this->assertSame('none', $item['registration']);
            }
            if ($item['title'] === $twoPrices) {
                $this->assertSame([0, 4000], [$item['pricingLevels'][0]['memberPrice']['amount'], $item['pricingLevels'][0]['nonmemberPrice']['amount']]);
                $this->assertSame('nonmember', $item['priceFor']);
            }
        }
        $drafts = array_map(static fn (Event $event): string => $event->public_id, $this->managed(EventState::Draft));
        $this->assertNotEmpty($drafts);
        $this->assertSame([], array_values(array_intersect($drafts, array_column($items, 'id'))));
        foreach (['privateEvent', 'privateMeeting', 'privateMeetingDay'] as $row) {
            $this->assertNotContains(SampleSetWords::EVENTS[$row]['title'], $titles);
        }
        $this->assertContains(SampleSetWords::EVENTS['newMemberOrientation']['title'], $titles, 'A class for members is shown to a visitor, short.');
        $this->assertGreaterThan(0, $short);
    }

    public function test_the_sample_member_sees_the_members_classes_at_the_members_price(): void
    {
        $ada = $this->person('Ada');
        $signedIn = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->signedIn($ada));

        $items = $this->calendar($signedIn['headers']);

        $orientation = array_values(array_filter($items, static fn (array $item): bool => $item['title'] === SampleSetWords::EVENTS['newMemberOrientation']['title']));
        $this->assertNotEmpty($orientation);
        $this->assertSame('members', $orientation[0]['whoCanCome']['audience']);
        foreach ($items as $item) {
            $this->assertSame('member', $item['priceFor']);
        }
    }

    public function test_the_sample_member_who_signs_in_teaches_a_class_to_come_and_two_or_three_classes_name_their_instructors(): void
    {
        $ada = $this->person('Ada');
        $signedIn = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->signedIn($ada));

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200)->assertJsonPath('teaching', true);
        $today = CarbonImmutable::now();
        $taught = $this->callOperation('GET', '/api/v1/events?from='.$today->format('Y-m-d').'&until='.$today->addDays(60)->format('Y-m-d').'&coming=true&instructorId='.$ada->public_id, headers: $signedIn['headers'])->assertStatus(200);
        $this->assertNotEmpty($taught->json('items'));
        $this->assertSame(true, $taught->json('items.0.yours.mayTakeAttendance'));
        // Other tests of the run name instructors of their own, and loads of the set weeks on name more: only
        // the classes the set's teachers were named on by a load of this day are counted. A load walks its
        // clock on as it goes, so a day on from now is the bound.
        $teachers = array_map(fn (SamplePerson $sample): int => $this->person($sample->firstName)->id, array_slice(SampleRoster::people(), 0, 3));
        $classes = DB::table('event_instructors')->whereIn('person_id', $teachers)->where('created_at', '<', $today->addDay())->distinct()->count('event_id');
        $this->assertGreaterThanOrEqual(2, $classes);
        // A load at another hour of the run, by another test of the folder, names the classes that are next
        // from its own moment, so the count has no upper bound across the run; no class of the set's teachers
        // names more than two, whatever other tests of the run name on classes of their own.
        $ofTheSet = DB::table('event_instructors')->whereIn('person_id', $teachers)->select('event_id');
        $this->assertLessThanOrEqual(2, (int) DB::table('event_instructors')->whereIn('event_id', $ofTheSet)->selectRaw('count(*) as taught')->groupBy('event_id')->orderByDesc('taught')->value('taught'));
    }

    public function test_the_sample_member_who_signs_in_holds_open_offers_to_teach_courses_she_is_an_instructor_of(): void
    {
        $ada = $this->person('Ada');

        $offers = DB::table('teaching_offers')->where('person_id', $ada->id)->whereNull('ended_at')->get()->all();

        $this->assertNotEmpty($offers);
        $this->assertLessThanOrEqual(3, count($offers));
        foreach ($offers as $offer) {
            $this->assertNull($offer->event_id, 'It is an offer for a course.');
            $this->assertSame([$ada->id], $this->app->make(CourseInstructorList::class)->listInstructors((int) $offer->course_id, [$ada->id]));
        }
    }

    public function test_a_past_class_has_its_attendance_taken_one_late_one_a_no_show_and_completions_submitted(): void
    {
        $submitted = DB::table('events')->whereNotNull('attendance_submitted_at')
            ->whereIn('id', DB::table('event_instructors')->where('person_id', $this->person('Ada')->id)->select('event_id'))->pluck('id')->all();
        $this->assertCount(1, $submitted);
        $checkIns = DB::table('event_check_ins')->join('event_registrations', 'event_registrations.id', '=', 'event_check_ins.event_registration_id')->where('event_registrations.event_id', $submitted[0]);
        $this->assertGreaterThan(0, (clone $checkIns)->count());
        $this->assertSame(1, (clone $checkIns)->where('event_check_ins.late', true)->count());
        $this->assertSame(1, DB::table('event_no_shows')->join('event_registrations', 'event_registrations.id', '=', 'event_no_shows.event_registration_id')->where('event_registrations.event_id', $submitted[0])->count());
        $this->assertGreaterThan(0, DB::table('event_registrations')->where('event_id', $submitted[0])->whereNotNull('completed_at')->count());
    }

    public function test_six_sample_people_missed_classes_with_a_warning_one_acknowledged_a_block_that_waits_one_approved_one_declined_and_one_excused(): void
    {
        $names = [];
        foreach (SampleRoster::people() as $sample) {
            $names[$sample->number] = $sample->firstName;
        }
        $noShows = $this->app->make(NoShows::class);
        $expected = ['waiting' => ['pending'], 'blocked' => ['approved'], 'declined' => ['declined'], 'excused' => ['withdrawn']];
        foreach (NoShowSamples::PEOPLE as $purpose => $number) {
            $person = $this->person($names[$number]);
            $blocks = DB::table('registration_blocks')->where('person_id', $person->id)->orderBy('id')->pluck('state')->all();
            if ($purpose === 'warning') {
                $this->assertNotNull($noShows->findWarning($person), 'The warning is not acknowledged.');
                $this->assertSame([], $blocks, "{$purpose} has no block.");
            } elseif ($purpose === 'acknowledged') {
                $this->assertNull($noShows->findWarning($person), 'The warning is acknowledged.');
                $this->assertSame(1, DB::table('event_registrations')->where('person_id', $person->id)->where('no_show_acknowledged_by_person_id', $person->id)->count());
                $this->assertSame([], $blocks, "{$purpose} has no block.");
            } else {
                $this->assertSame($expected[$purpose], $blocks, "{$purpose}'s block.");
            }
            $excused = DB::table('event_registrations')->where('person_id', $person->id)->whereNotNull('no_show_excused_at')->count();
            $this->assertSame($purpose === 'excused' ? 1 : 0, $excused, "{$purpose}'s no-shows excused.");
        }
    }

    public function test_only_the_timed_class_has_its_instructors_times(): void
    {
        // The set's own classes, those its instructors teach, whatever other tests of the run left.
        $samplePeople = DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', 'like', '%.sample@example.org')->select('person_id');
        $ofTheSet = DB::table('event_instructors')->whereIn('person_id', $samplePeople)->select('event_id');
        $entries = DB::table('event_time_entries')->join('event_meetings', 'event_meetings.id', '=', 'event_time_entries.meeting_id')
            ->join('events', 'events.id', '=', 'event_meetings.event_id')->whereIn('events.id', $ofTheSet)
            ->get(['events.id as event_id', 'events.attendance_submitted_at', 'event_time_entries.person_id', 'event_time_entries.started_at', 'event_time_entries.stopped_at'])->all();
        $classes = array_values(array_unique(array_map(static fn (object $row): int => (int) $row->event_id, $entries)));

        $this->assertCount(1, $classes, 'One class has times.');
        $event = $this->app->make(EventRepository::class)->byKeys($classes)[0];
        $this->assertTrue($this->app->make(TimedClasses::class)->isTimed($event), 'It is the timed class.');
        $this->assertNotNull($entries[0]->attendance_submitted_at, 'Its attendance is submitted.');
        $ada = $this->person('Ada')->id;
        $this->assertSame([], array_filter($entries, static fn (object $row): bool => (int) $row->person_id !== $ada || $row->started_at === null || $row->stopped_at === null), 'Its instructor has a start and a stop at each meeting.');
    }

    public function test_the_submitted_class_has_a_pay_line_for_its_instructor_and_one_line_is_approved(): void
    {
        $submitted = DB::table('events')->whereNotNull('attendance_submitted_at')
            ->whereIn('id', DB::table('event_instructors')->where('person_id', $this->person('Ada')->id)->select('event_id'))->sole(['id']);
        $pay = DB::table('person_earnings')->where('event_id', $submitted->id)->where('type', 'pay')->get(['person_id', 'terms_type'])->all();

        $this->assertCount(1, $pay, 'Its instructor has one pay line, made as its attendance was submitted.');
        $this->assertSame([$this->person('Ada')->id, 'hourly'], [(int) $pay[0]->person_id, $pay[0]->terms_type]);
        $this->assertSame(1, DB::table('person_earning_approvals')->whereIn('person_earning_id', DB::table('person_earnings')->where('event_id', $submitted->id)->select('id'))->count(), 'One line of the class is approved.');
    }

    public function test_every_course_pays_a_flat_fee_and_the_course_of_the_submitted_class_pays_by_the_hours_taught(): void
    {
        $submitted = DB::table('events')->whereNotNull('attendance_submitted_at')
            ->whereIn('id', DB::table('event_instructors')->where('person_id', $this->person('Ada')->id)->select('event_id'))->sole(['course_id']);
        $courses = array_map(static fn (array $words): string => $words[0], SampleSetWords::COURSES);
        $rows = DB::table('course_pay_arrangements')->join('courses', 'courses.id', '=', 'course_pay_arrangements.course_id')->whereIn('courses.name', $courses)
            ->get(['course_pay_arrangements.course_id', 'course_pay_arrangements.type', 'course_pay_arrangements.per', 'course_pay_arrangements.hours'])->all();

        $this->assertCount(count(array_unique($courses)), $rows, 'Every sample course says how it pays.');
        foreach ($rows as $row) {
            $this->assertSame((int) $row->course_id === (int) $submitted->course_id ? ['hourly', null, 'taught'] : ['flat', 'class', null], [$row->type, $row->per, $row->hours]);
        }
        $key = (int) DB::table('events')->whereNotNull('attendance_submitted_at')->where('course_id', $submitted->course_id)->whereIn('id', DB::table('event_instructors')->where('person_id', $this->person('Ada')->id)->select('event_id'))->value('id');
        $event = $this->app->make(EventRepository::class)->byKeys([$key])[0];
        $this->assertTrue($this->app->make(TimedClasses::class)->isTimed($event), 'The class whose attendance is submitted is timed.');
    }

    public function test_the_sample_member_holds_a_seat_in_a_later_class_that_rests_on_her_woodshop_seat(): void
    {
        $this->assertHerLaterSeat();
    }

    public function test_the_next_woodshop_class_has_three_seats_left_and_the_next_laser_class_is_full_as_a_visitor_reads_them(): void
    {
        $this->assertTheNextClassesSeats();
    }

    public function test_no_registration_is_for_a_person_the_events_audience_or_age_lines_shut_out(): void
    {
        $statuses = $this->app->make(MembershipStatuses::class);
        $ages = $this->app->make(PersonAges::class);
        $book = $this->app->make(EventRepository::class);
        $checked = 0;
        // The sample people's registrations alone: other tests of the run leave registrations of their own.
        $samples = DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', 'like', '%.sample@example.org')->pluck('person_id')->all();
        foreach (DB::table('event_registrations')->whereNull('canceled_at')->whereIn('person_id', $samples)->get() as $row) {
            $event = $book->byKeys([(int) $row->event_id])[0];
            $person = (new Person)->newQuery()->whereKey((int) $row->person_id)->sole();
            $start = ($book->meetingsOf([$event])[$event->id] ?? [])[0]->starts_at->toDateTimeImmutable();
            if ($start < now() || $event->state() !== EventState::Published) {
                continue;
            }
            $rules = $book->rulesOf($event);
            if ($rules->whoCanCome->audience->value === 'members') {
                $this->assertContains($statuses->getStatusNow($person)->status, [MembershipStatus::Good, MembershipStatus::Grace], $rules->title);
            }
            $age = $ages->getAgeOnDate($person, $start);
            $lines = $rules->whoCanCome->ageLines;
            foreach ($ages->listBands() as $band) {
                if ($age !== null && $band->contains($age)) {
                    $this->assertNotSame(AgeLine::NotAtAll, $lines->lineFor($band->from), $rules->title);
                }
            }
            $checked++;
        }
        $this->assertGreaterThan(10, $checked);
    }

    public function test_an_admin_sees_past_moved_canceled_draft_and_private_events(): void
    {
        $role = null;
        foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->app->make(RoleService::class)->page($page)) as $found) {
            if ($found->starting_key === 'events') {
                $role = $found;
            }
        }
        $this->assertNotNull($role);
        $admin = $this->asSystem(function () use ($role): array {
            $made = $this->app->make(CallerFixture::class)->signedIn();
            $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(RoleGrantService::class)->grantRole($made['person'], $role, null, ActedBy::system()));

            return $made;
        });

        $states = [];
        $moved = 0;
        $past = 0;
        $cursor = null;
        do {
            Once::flush();
            $response = $this->callOperation('GET', '/api/v1/events?state=draft,published,private,canceled'.($cursor === null ? '' : '&cursor='.$cursor), headers: $admin['headers'])->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                if (in_array($item['title'], array_column(SampleSetWords::EVENTS, 'title'), true)) {
                    $states[$item['state']] = true;
                    $moved += isset($item['move']) ? 1 : 0;
                    $past += $item['over'] ? 1 : 0;
                }
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        foreach (['published', 'canceled', 'draft', 'private'] as $state) {
            $this->assertArrayHasKey($state, $states);
        }
        $this->assertGreaterThan(0, $moved);
        $this->assertGreaterThan(0, $past);
    }

    public function test_the_standings_are_the_ones_the_set_says_worked_out_by_the_server(): void
    {
        $statuses = $this->app->make(MembershipStatuses::class);
        $roster = SampleRoster::of(SampleSize::small());

        foreach ($roster as $sample) {
            $expected = match (true) {
                $sample->suspended => MembershipStatus::Suspended,
                $sample->standing === SamplePerson::GOOD, $sample->standing === SamplePerson::ASSIGNED, $sample->household !== null => MembershipStatus::Good,
                $sample->standing === SamplePerson::GRACE => MembershipStatus::Grace,
                $sample->standing === SamplePerson::LAPSED => MembershipStatus::Lapsed,
                $sample->standing === SamplePerson::PENDING => MembershipStatus::Pending,
                default => null,
            };

            $this->assertSame($expected, $statuses->getStatusNow($this->person($sample->firstName))->status, $sample->name());
        }
    }

    public function test_no_two_events_meet_in_one_area(): void
    {
        $book = $this->app->make(EventRepository::class);
        $byArea = [];
        foreach ($this->managed(null) as $event) {
            if ($event->canceled_at === null) {
                $areas = $book->meetingAreasOf([$event]);
                foreach ($book->meetingsOf([$event])[$event->id] ?? [] as $meeting) {
                    $span = new MeetingSpan($meeting->starts_at->toDateTimeImmutable(), $meeting->ends_at->toDateTimeImmutable());
                    foreach ($areas[$meeting->id] ?? [] as $area) {
                        $held = $area->spanIn($span);
                        $byArea[$area->areaKey][] = [$held->start->getTimestamp(), $held->end->getTimestamp(), $event->id];
                    }
                }
            }
        }

        $this->assertNotEmpty($byArea);
        foreach ($byArea as $spans) {
            usort($spans, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
            for ($index = 1; $index < count($spans); $index++) {
                $this->assertGreaterThanOrEqual($spans[$index - 1][1], $spans[$index][0], 'No two events meet in one area.');
            }
        }
        $this->assertNull(EventPlan::firstClash((new EventPlan(new \DateTimeZone('UTC')))->plan('2026-11-14', 4, 4), SampleSetWords::EVENTS));
    }

    public function test_every_address_is_under_example_org_and_every_number_in_the_range_kept_for_fiction(): void
    {
        $records = $this->app->make(PersonRepository::class);
        $checked = 0;
        foreach (SampleRoster::of(SampleSize::small()) as $sample) {
            foreach ($records->getContactPoints($this->person($sample->firstName)) as $point) {
                if ($point->type === ContactPointType::Email) {
                    $this->assertStringEndsWith('@example.org', $point->value);
                } else {
                    $this->assertMatchesRegularExpression('/^\+1\d{3}55501\d\d$/', $point->value);
                }
                $checked++;
            }
        }

        $this->assertGreaterThanOrEqual(15, $checked);
    }

    public function test_each_task_list_holds_the_items_the_small_set_leaves(): void
    {
        $about = fn (TaskListKey $key, string $firstName): bool => array_filter($this->items($key), fn (TaskDetails $detail): bool => $detail->person?->id === $this->person($firstName)->id) !== [];

        $this->assertTrue($about(TaskListKey::ExpiredItems, 'Cora'), 'The locker brought paid through long ago is past the day it was to be cleared by.');
        $this->assertTrue($about(TaskListKey::Unreachable, $this->firstName(104)), 'The address with no number beside it bounced for good.');
        $this->assertTrue($about(TaskListKey::PaymentsWithNoMember, 'Dev'), 'A payment of the member is kept awaiting a decision.');
        $this->assertTrue($about(TaskListKey::InstructorRequests, SampleRoster::people()[2]->firstName), 'The sample member who teaches the class after next asks for it to be moved a week on.');
        $this->assertTrue($about(TaskListKey::TeachingOffers, SampleRoster::people()[0]->firstName), 'The sample member who signs in offers to teach a course that needs a teacher.');
        $this->assertTrue($about(TaskListKey::InstructorApplications, SampleRoster::people()[0]->firstName), 'The first sample member who signs in applies to teach three courses.');
        $keys = DB::table('integration_keys')->whereIn('name', SampleSetWords::QUIET_KEYS)->whereNull('revoked_at')->pluck('public_id')->all();
        $quiet = array_filter($this->items(TaskListKey::GoneQuiet), static fn (TaskDetails $detail): bool => in_array($detail->recordId->value, $keys, true));
        $this->assertCount(2, $quiet, 'Both keys expected to call every day have not called for ten days.');
        $this->assertGreaterThanOrEqual(2, count($this->items(TaskListKey::SecurityEvents)), 'Two runs of wrong passwords are counted past the alert.');
    }

    public function test_a_load_over_an_older_load_whose_rooms_are_not_there_makes_them_and_goes_on(): void
    {
        // The tests of a run share one database, so the older shape and what a load makes of it are
        // rolled back.
        DB::beginTransaction();
        try {
            $this->overAnOlderLoad();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Make the areas of a load not found by their names, the site and the building among them, and load
     * twice.
     */
    private function overAnOlderLoad(): void
    {
        // The nearest thing a test can make to a load made before the areas' chapter: its rows are no
        // longer found by their names.
        $names = [...array_values(SampleSetWords::EVENT_AREAS), SampleSetWords::SITE, SampleSetWords::BUILDING];
        $this->asSystem(fn (): bool => DB::transaction(function () use ($names): bool {
            $areas = $this->app->make(Areas::class);
            foreach ((new Area)->newQuery()->whereIn('name', $names)->whereNull('retired_at')->get() as $area) {
                self::assertInstanceOf(Area::class, $areas->change($area, new AreaChange($area->name.' of an older load', false, null, false, null)));
            }

            return true;
        }));

        $this->load();

        foreach ($names as $name) {
            $this->assertTrue(DB::table('areas')->where('name', $name)->whereNull('retired_at')->exists(), $name);
        }
        $this->load();
    }

    public function test_the_orientation_lists_the_access_card_alone_every_holder_meets_its_joined_list_and_a_second_load_adds_nothing(): void
    {
        $orientation = (new Certification)->newQuery()->where('name', CertificationSamples::CERTIFICATIONS['orientation'][0])->sole();
        $own = (new Requirement)->newQuery()->where('certification_id', $orientation->id)->orderBy('position')->get();
        $this->assertSame([[RequirementType::Credential, CredentialAccepts::AccessCard]], $own->map(static fn (Requirement $requirement): array => [$requirement->type, $requirement->accepts])->all(), 'Its own list is the access card alone.');
        $requirements = $this->app->make(CertificationRequirements::class);
        $this->assertSame(['agreement', 'identityCheck', 'credential'], array_map(static fn (JoinedRequirement $joined): string => $joined->requirement->type->value, $requirements->joined([$orientation])[$orientation->id] ?? []), 'It takes the agreement and the ID check from the site.');
        $holders = array_values(array_unique((new CertificationHolding)->newQuery()->where('certification_id', $orientation->id)->whereNull('revoked_at')->pluck('person_id')->all()));
        $this->assertNotSame([], $holders);
        $people = array_values((new Person)->newQuery()->whereKey($holders)->get()->all());
        $this->assertSame([], $requirements->unmet($people, [$orientation], now()->toDateTimeImmutable()), 'Every holder of the orientation meets its joined list.');
        $member = (new Membership)->newQuery()->whereNotIn('person_id', $holders)->whereNotIn('person_id', DB::table('identity_checks')->select('person_id'))->exists();
        $this->assertTrue($member, 'A member who has joined and not yet done orientation has no ID check.');
        $counts = [DB::table('identity_checks')->count(), DB::table('access_cards')->count(), DB::table('agreement_signatures')->count()];

        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertSame($counts, [DB::table('identity_checks')->count(), DB::table('access_cards')->count(), DB::table('agreement_signatures')->count()], 'A second load records no check, assigns no card and signs nothing.');
    }

    public function test_the_sample_places_require_them_and_the_bench_people_keep_their_answers_while_a_member_without_the_orientation_is_refused(): void
    {
        $areas = $this->app->make(SampleAreas::class);
        $building = $areas->named(AccessBenchFixture::READER_AREA);
        $this->assertNotNull($building);
        $decision = $this->app->make(AccessDecision::class);
        $ask = static fn (Person $person, Tool|Area $place): AccessResult => $decision->decide(new AccessQuestion($person, new \DateTimeImmutable, true, null, AccessCredentialType::Badge, 1, $place));
        $expected = [
            AccessBenchFixture::GOOD_STANDING => [true, [], null],
            AccessBenchFixture::IN_GRACE => [true, [], AccessNotice::PaymentOverdue],
            AccessBenchFixture::SUSPENDED => [false, [AccessReason::Suspended], null],
            AccessBenchFixture::NO_MEMBERSHIP => [false, [AccessReason::NoMembership], null],
            AccessBenchFixture::NOT_JOINED_YET => [false, [AccessReason::MembershipPending], null],
            AccessBenchFixture::LAPSED => [false, [AccessReason::MembershipLapsed], null],
        ];
        foreach ($expected as $code => $response) {
            $person = $this->app->make(AccessBenchFixture::class)->personOf($code);
            $this->assertInstanceOf(Person::class, $person);
            $given = $ask($person, $building);
            $this->assertSame($response, [$given->allowed, $given->reasons, $given->notice], AccessBenchFixture::PEOPLE[$code][0].' answers as before at the bench reader\'s place.');
        }

        $saw = (new Tool)->newQuery()->where('name', 'Table saw')->sole();
        $requirements = $this->app->make(PlaceRequirements::class)->ofTool($saw, $saw->area?->chain() ?? new AreaChain([]));
        $this->assertSame([['Table saw', true, null], [CertificationSamples::CERTIFICATIONS['orientation'][0], true, AccessBenchFixture::READER_AREA]], array_map(static fn (PlaceRequirement $requirement): array => [$requirement->certification->name, $requirement->required, $requirement->from?->name], $requirements));
        $jointer = (new Course)->newQuery()->where('name', SampleSetWords::COURSES['jointerPlanerBandsaw'][0])->sole();
        $required = $this->app->make(CourseCertifications::class)->requiredOf([$jointer->id])[$jointer->id] ?? [];
        $this->assertSame([['Wood shop safety', SampleSetWords::COURSES['woodshopSafety'][0]]], array_map(static fn (Certification $certification): array => [$certification->name, $certification->course?->name], $required), 'A sample course requires what another sample course grants.');

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData');
        $actors = $this->app->make(ActorContext::class);
        $member = $actors->actingAs($system, fn (): Person => $this->app->make(AccessCheckFixture::class)->inGoodStanding());
        $refused = $ask($member, $building);
        $lines = AccessWords::of($refused, $member->display_name);
        // The orientation's name with ` needed` is longer than a line, and so is `Take ` and its course: the second line is the name.
        $this->assertSame([[AccessReason::CertificationMissing], 'Not certified', CertificationSamples::CERTIFICATIONS['orientation'][0]], [$refused->reasons, $lines->line1, $lines->line2]);
        $orientation = (new Certification)->newQuery()->where('name', CertificationSamples::CERTIFICATIONS['orientation'][0])->sole();
        // The member is given first what the orientation's joined list asks (CERT-15).
        $actors->actingAs($system, fn (): ?int => $this->app->make(SampleRequirements::class)->before($member, [$orientation], $this->app->make(SampleAdminFixture::class)->sampleAdmin()));
        $actors->actingAs($system, fn (): mixed => $this->app->make(CertificationHoldings::class)->grant($member, $orientation, GrantMethod::Hand, ActedBy::system(), 'Walked through the building.'));
        $this->assertTrue($ask($member, $building)->allowed, 'Granted, the member is let in.');
    }

    public function test_the_site_lists_the_agreement_and_the_id_check_the_building_asks_them_from_the_site_and_the_orientation_is_required_to_enter(): void
    {
        $areas = $this->app->make(SampleAreas::class);
        $site = $areas->site();
        $building = $areas->named(AccessBenchFixture::READER_AREA);
        $this->assertNotNull($site);
        $this->assertNotNull($building);
        $placeAgreement = $this->app->make(SampleAgreements::class)->liabilityWaiver();
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData');
        $admin = $this->app->make(ActorContext::class)->actingAs($system, fn (): array => $this->app->make(CallerFixture::class)->admin($this->app->make(SampleAdminFixture::class)->signingInWith('samples-'.bin2hex(random_bytes(6)).'@example.org')));

        $listed = static fn (array $items): array => array_map(static fn (array $item): array => [$item['type'], $item['document']['id'] ?? null, $item['from']['id'] ?? null], $items);
        $this->assertSame([['agreement', $placeAgreement->public_id, null], ['identityCheck', null, null]], $listed((array) $this->callOperation('GET', '/api/v1/areas/'.$site->public_id, headers: $admin['headers'])->assertStatus(200)->json('requirements')));
        $this->assertSame([['agreement', $placeAgreement->public_id, $site->public_id], ['identityCheck', null, $site->public_id]], $listed((array) $this->callOperation('GET', '/api/v1/areas/'.$building->public_id, headers: $admin['headers'])->assertStatus(200)->json('requirements')));
        $required = (array) $this->callOperation('GET', '/api/v1/certifications?limit=200&requiredToEnter=true', headers: $admin['headers'])->assertStatus(200)->json('items');
        $this->assertContains(CertificationSamples::CERTIFICATIONS['orientation'][0], array_column($required, 'name'));
    }

    /**
     * The sample set's published events from four weeks back to four ahead, as a caller reads the calendar.
     *
     * @param  array<string, string>  $headers  The caller's headers; none for a visitor.
     * @return list<array<string, mixed>>
     */
    private function calendar(array $headers): array
    {
        $today = now()->utc();
        $query = 'from='.$today->subDays(28)->format('Y-m-d').'&until='.$today->addDays(28)->format('Y-m-d');
        $titles = array_column(SampleSetWords::EVENTS, 'title');
        $items = [];
        $cursor = null;
        do {
            Once::flush();
            $response = $this->callOperation('GET', '/api/v1/events?'.$query.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                if (in_array($item['title'], $titles, true)) {
                    $items[] = $item;
                }
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }

    /**
     * The sample set's events in a state, or every one, through the events part's list.
     *
     * @param  ?EventState  $state  The state; null for any.
     * @return list<Event>
     */
    private function managed(?EventState $state): array
    {
        $lists = $this->app->make(EventLists::class);
        $events = [];
        foreach (SampleSetWords::CATEGORIES as $name) {
            $category = DB::table('event_categories')->where('name', $name)->whereNull('retired_at')->value('public_id');
            foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $lists->calendar(new CalendarFilter(null, null, categoryId: (string) $category, states: $state === null ? EventState::cases() : [$state]), true, $page, everyEvent: true)) as $event) {
                $events[$event->id] = $event;
            }
        }

        return array_values($events);
    }
}
