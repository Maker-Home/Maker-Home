<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Authorizer;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Certifications\CertificationRepository;
use App\Contracts\Events\CourseRepository;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonAges;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventState;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\ClassRequests\ClassRequest;
use App\Models\Courses\Course;
use App\Models\EventCategories\EventCategory;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Services\Certifications\Certifications;
use App\Services\ClassRequests\ClassRequests;
use App\Services\Courses\CourseInstructors;
use App\Services\EventCategories\EventCategories;
use App\Services\Events\EventInstructors;
use App\Services\Imports\CourseImport;
use App\Services\Imports\EventImport;
use App\Services\Imports\ImportComparison;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRecordsMadeNotices;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\ClassRequests\ClassRequestAsk;
use App\Support\Courses\NewCourse;
use App\Support\Events\CourseDetails;
use App\Support\Events\PricingLevelInput;
use App\Support\Imports\CourseNameMatch;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Permissions\StartingRoles;
use App\Support\Settings\SettingChecks;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\CourseFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Roles\GrantsPermissions;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The courses the import makes from a source's events (docs/design.md MIG-2, MIG-6, CERT-3, CERT-11): an
 * event with a tag, none of which marks a general event, whose whole title names no course gets a course made
 * from it, linked to the title as compared, and is a class of it in the same run; its hosts here are the
 * course's instructors, holding its certification for teachers, which carries no permissions; later events
 * of the title are classes of it and nothing is made twice or added to its list; a person's course of the
 * name wins over the made one, and two leave the event general; a title holding a course's name makes none;
 * the course certification map names what it grants, else the one certification of the same words, else
 * nothing, listed; a dry run makes nothing and lists what a real run would; completing a class of it grants
 * its certification, and one held already is refused and the completion stands; a made course is for 18 and over; a class none of whose hosts
 * can teach it is brought as a draft and published by the run that first finds one; and the Membership role
 * is told how many courses a run made.
 */
final class ImportCoursesTest extends ImportsTestCase
{
    use GrantsPermissions;

    public function test_an_event_whose_title_names_no_course_gets_a_course_made_from_its_facts(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $title = "Drill Press Orientation {$tail}";
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [
            ImportFields::TITLE => "  {$title} ",
            ImportFields::DESCRIPTION => 'Learn the laser cutter.',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_MEMBERS,
            ImportFields::tagField(0) => "Laser {$tail}",
            ImportFields::tagField(1) => "Sign-off {$tail}",
        ]));

        $run = $this->importFrom($source);

        $course = $this->madeCourse($source, $title);
        $level = $course->pricingLevels[0];
        $this->assertSame([$title, 'Learn the laser cutter.', 1, 1500, 2500, null, 12, EventAudience::Members, null], [
            $course->name, $course->description, count($course->pricingLevels), $level->memberPrice?->amount, $level->nonmemberPrice?->amount, $level->materialsFee, $course->seats, $course->whoCanCome->audience, $course->lengthSeconds,
        ]);
        $this->assertSame(["Laser {$tail}", "Sign-off {$tail}"], $this->stored(EventCategory::class)->whereIn('id', $course->categoryKeys)->orderBy('name')->pluck('name')->all());
        $this->assertSame(2, $run->madeCount, 'The course and its class.');
        $shown = fn (int $amount): string => LedgerAmounts::words(new Money($amount, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)));
        $this->assertContains(['courses', 'ev-1', "A course named {$title} was made from this event and linked to its title: a member's price of {$shown(1500)} and a nonmember's price of {$shown(2500)}, 12 seats, ages 18 and up, categories Laser {$tail}, Sign-off {$tail}, no instructors, and it grants nothing. Check its prices and seats, the ages it takes, what it grants, and who teaches it.", null], $this->differencesOf($run));
        $this->assertContains([ImportComparison::COURSES_MADE, 1, 0], $this->comparison($run));
    }

    public function test_a_made_course_is_closed_to_each_age_band_under_18_and_open_to_18_and_over(): void
    {
        $source = $this->classSource();
        $title = 'Band Saw Basics '.$this->tail();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title]));

        $this->importFrom($source);

        $expected = [];
        foreach ($this->app->make(PersonAges::class)->listBands() as $band) {
            $expected[$band->from] = $band->until !== null && $band->from < 18 ? AgeLine::NotAtAll : AgeLine::Alone;
        }
        $this->assertSame(2, count(array_filter($expected, static fn (AgeLine $line): bool => $line === AgeLine::NotAtAll)), 'Two bands under 18 by the settings.');
        $this->assertSame($expected, $this->madeCourse($source, $title)->whoCanCome->ageLines->all());
    }

    public function test_the_made_course_is_linked_to_the_title_as_compared_and_the_event_is_a_class_of_it_in_the_same_run(): void
    {
        $source = $this->classSource();
        $title = 'Intro to Riveting '.$this->tail();
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => $reference]));

        $this->importFrom($source);

        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Course->value)->sole();
        $this->assertSame(CourseNameMatch::normalized($title), $link->source_reference);
        $event = $this->broughtEvent($source, 'ev-1');
        $this->assertSame([$link->course_id, EventState::Published, [$host->id]], [$event->course_id, $event->state(), $this->instructorKeys($event)]);
    }

    public function test_the_hosts_here_are_the_courses_instructors_holding_its_certification_for_teachers_and_a_host_nobody_here_is_left_off(): void
    {
        $source = $this->classSource();
        $title = 'Metal Lathe Basics '.$this->tail();
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => 'pe-nobody', ImportFields::instructorField(1) => $reference]));

        $run = $this->importFrom($source);

        $course = $this->stored(Course::class)->whereKey($this->madeCourse($source, $title)->key)->sole();
        $teachers = $course->instructor_certification_id;
        $this->assertNotNull($teachers, 'Its certification for teachers is made with its first instructor.');
        $this->assertSame([$host->id], $this->stored(CertificationHolding::class)->where('certification_id', $teachers)->whereNull('revoked_at')->pluck('person_id')->all());
        $this->assertSame(0, DB::table('certification_permissions')->where('certification_id', $teachers)->count(), 'It carries no permissions.');
        $lines = array_column($this->differencesOf($run), 2);
        $this->assertContains('Its host pe-nobody is not a person here yet, so they are not named an instructor.', $lines);
        $this->assertNotEmpty(array_filter($lines, static fn (string $line): bool => str_contains($line, ', 1 instructor, and it grants')));
    }

    public function test_later_events_of_the_title_are_classes_of_the_made_course_nothing_is_made_twice_and_no_host_is_added_to_its_list(): void
    {
        $source = $this->classSource();
        $title = 'Sewing Machine Basics '.$this->tail();
        [$first, $firstReference] = $this->host($source);
        $records = [
            self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => $firstReference]),
            self::eventRecord('ev-2', $this->moment(6), [ImportFields::TITLE => mb_strtoupper($title), ImportFields::instructorField(0) => $firstReference]),
        ];
        $this->held->hold($source->name(), ...$records);
        $this->importFrom($source);
        [, $secondReference] = $this->host($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...[...$records, self::eventRecord('ev-3', $this->moment(7), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => $secondReference])]);

        $later = $this->importFrom($source);

        $course = $this->madeCourse($source, $title);
        $this->assertSame(1, $this->stored(Course::class)->where('name', $title)->count(), 'One course of the title.');
        $this->assertSame(1, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Course->value)->count());
        foreach (['ev-1', 'ev-2', 'ev-3'] as $externalId) {
            $this->assertSame($course->key, $this->broughtEvent($source, $externalId)->course_id, "{$externalId} is a class of it.");
        }
        $teachers = (int) $this->stored(Course::class)->whereKey($course->key)->value('instructor_certification_id');
        $this->assertSame([$first->id], $this->stored(CertificationHolding::class)->where('certification_id', $teachers)->whereNull('revoked_at')->pluck('person_id')->all(), 'A later run adds nobody to its list.');
        $this->assertContains([ImportComparison::COURSES_MADE, 0, 0], $this->comparison($later));
    }

    public function test_a_course_a_person_made_beside_the_made_one_is_the_classs_course_and_two_leave_the_event_a_general_event(): void
    {
        $source = $this->classSource();
        $title = 'Kiln Firing '.$this->tail();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title]));
        $this->importFrom($source);
        $made = $this->madeCourse($source, $title);
        $courses = $this->app->make(CourseFixture::class);
        $own = $courses->course(new NewCourse($title, 'A course a person made.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, []));
        $this->held->hold($source->name(), self::eventRecord('ev-2', $this->moment(6), [ImportFields::TITLE => $title]), self::eventRecord('ev-3', $this->moment(7), [ImportFields::TITLE => $title]));

        $second = $this->importFrom($source);

        $this->assertSame([$own->id, $own->id], [$this->broughtEvent($source, 'ev-2')->course_id, $this->broughtEvent($source, 'ev-3')->course_id]);
        $this->assertSame([['courses', CourseNameMatch::normalized($title), CourseImport::MADE_BY_PERSON, null]], array_values(array_filter($this->differencesOf($second), static fn (array $line): bool => $line[2] === CourseImport::MADE_BY_PERSON)), 'Listed once a run.');
        $this->assertSame(1, $this->stored(Course::class)->whereKey($made->key)->count());

        $courses->course(new NewCourse($title, 'Another a person made.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, []));
        $this->held->hold($source->name(), self::eventRecord('ev-4', $this->moment(8), [ImportFields::TITLE => $title]));

        $third = $this->importFrom($source);

        $this->assertNull($this->broughtEvent($source, 'ev-4')->course_id, 'A general event.');
        $this->assertContains(['events', 'ev-4', "It matches more than one course: {$title}, {$title}.", null], $this->differencesOf($third));
    }

    public function test_a_title_that_holds_a_courses_name_makes_no_course_and_is_a_general_event_listed(): void
    {
        $source = $this->classSource();
        $name = 'Shop Safety '.$this->tail();
        $this->app->make(CourseFixture::class)->course(new NewCourse($name, 'A sample course.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, []));
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => "{$name} - Evening"]));

        $run = $this->importFrom($source);

        $this->assertNull($this->broughtEvent($source, 'ev-1')->course_id);
        $this->assertSame(0, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Course->value)->count());
        $this->assertSame([['events', 'ev-1', "Its title holds the name of {$name}; it was left a general event.", null]], $this->differencesOf($run));
    }

    public function test_the_map_names_what_a_made_course_grants_as_drawn_one_it_cannot_take_is_listed_and_an_empty_entry_grants_nothing(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $named = $this->certification("Wood Shop {$tail}");
        $other = $this->app->make(CourseFixture::class)->course(new NewCourse("Another Course {$tail}", 'A course a person made.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, []));
        DB::transaction(function () use ($other, $named): void {
            $this->app->make(Certifications::class)->setGrantedByCourse($other->id, [$named->id], []);
        });
        $deleted = $this->certification("Old Saw {$tail}");
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->delete($deleted));
        $sameWords = $this->certification("Bandsaw {$tail}");
        $this->settings->set(ImportSettings::COURSE_CERTIFICATION_MAP, [$source->name() => ["table-saw class {$tail}" => [$named->public_id, $deleted->public_id], "BANDSAW {$tail}" => []]]);
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => "Table Saw Class {$tail}"]), self::eventRecord('ev-2', $this->moment(6), [ImportFields::TITLE => "Bandsaw {$tail}"]));

        $run = $this->importFrom($source);

        $this->assertSame($this->madeCourse($source, "Table Saw Class {$tail}")->key, $named->refresh()->course_id, 'Taken as drawn, from the course that granted it.');
        $this->assertContains(['courses', 'ev-1', "The course certification map names Old Saw {$tail} for this title, which is deleted, so the course does not grant it.", null], $this->differencesOf($run));
        $this->assertNull($sameWords->refresh()->course_id, 'An empty entry grants nothing, whatever the words.');
    }

    public function test_where_the_map_is_silent_the_one_certification_of_the_same_words_is_granted(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $certification = $this->certification("Orientation - Laser Cutter {$tail}");
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => "Laser Cutter {$tail} Orientation"]));

        $run = $this->importFrom($source);

        $this->assertSame($this->madeCourse($source, "Laser Cutter {$tail} Orientation")->key, $certification->refresh()->course_id);
        $this->assertNotEmpty(array_filter(array_column($this->differencesOf($run), 2), static fn (string $line): bool => str_contains($line, "and it grants Orientation - Laser Cutter {$tail}.")));
    }

    public function test_where_no_certification_or_two_are_the_same_words_the_course_grants_nothing_and_is_listed(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $first = $this->certification("Wood Shop {$tail} Basics");
        $second = $this->certification("Basics - Wood Shop {$tail}");
        $this->held->hold($source->name(), self::eventRecord('ev-none', $this->moment(5), [ImportFields::TITLE => "Glass Fusing {$tail}"]), self::eventRecord('ev-two', $this->moment(6), [ImportFields::TITLE => "Wood Shop Basics {$tail}"]));

        $run = $this->importFrom($source);

        $this->assertSame([null, null], [$first->refresh()->course_id, $second->refresh()->course_id]);
        $lines = $this->differencesOf($run);
        $this->assertContains(['courses', 'ev-none', "The course grants no certification: no certification's name is the same words as the title. Name one in the course certification map or on the course.", null], $lines);
        $this->assertContains(['courses', 'ev-two', "The course grants no certification: more than one certification's name is the same words as the title: Wood Shop {$tail} Basics, Basics - Wood Shop {$tail}. Name one in the course certification map or on the course.", null], $lines);
    }

    public function test_a_dry_run_makes_no_course_and_counts_and_lists_what_a_real_run_would(): void
    {
        $source = $this->classSource();
        $title = 'Soldering Basics '.$this->tail();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title]));

        $run = $this->importFrom($source, dryRun: true);

        $this->assertSame(0, $this->stored(Course::class)->where('name', $title)->count());
        $this->assertSame(0, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->count());
        $this->assertSame(2, $run->madeCount);
        $this->assertContains([ImportComparison::COURSES_MADE, 1, 0], $this->comparison($run));
        $this->assertNotEmpty(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === 'courses' && str_starts_with($line[2], "A course named {$title} was made")));
    }

    public function test_completing_a_class_of_a_made_course_grants_its_certification_and_one_held_already_is_refused_while_the_completion_stands(): void
    {
        $this->swap(Authorizer::class, $this->app->make(PermissionFunction::class));
        $source = $this->classSource();
        $tail = $this->tail();
        $certification = $this->certification("Orientation - Metal Shop {$tail}");
        [, $hostReference] = $this->host($source);
        [$holder, $holderReference] = $this->host($source);
        [$newcomer, $newcomerReference] = $this->host($source);
        $this->assertTrue($this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(CertificationRepository::class)->grant(null, $holder, $certification))));
        $held = $this->stored(CertificationHolding::class)->where('person_id', $holder->id)->where('certification_id', $certification->id)->sole()->getAttributes();
        $start = CarbonImmutable::now()->utc()->addHour()->startOfMinute();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $start, [
            ImportFields::TITLE => "Metal Shop {$tail} Orientation",
            ImportFields::instructorField(0) => $hostReference,
            ...self::registration(0, 're-holder', $holderReference),
            ...self::registration(1, 're-newcomer', $newcomerReference),
        ]));
        $this->importFrom($source);
        $class = $this->broughtEvent($source, 'ev-1');
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $class->id)->sole();
        $admin = $this->people->withSignIn();
        $this->grantRoleWithEveryPermission($admin);
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->app->make(CallerFixture::class)->caller($admin));
        $as = ['Authorization' => 'Bearer '.$token];
        // The class has no place, so it would ask what the areas at the top list, which other tests leave;
        // this test is of what completing it grants, so it is held online, which asks no place's agreements.
        DB::transaction(function () use ($class): void {
            $stored = $this->stored(Event::class)->whereKey($class->id)->sole();
            $stored->forceFill(['place_type' => EventPlaceType::Online->value, 'online_link' => 'https://meet.example.org/orientation', 'place_words' => null])->save();
        });
        $this->travelTo($meeting->starts_at);

        foreach ([$holder, $newcomer] as $person) {
            $registration = $this->stored(Registration::class)->where('event_id', $class->id)->where('person_id', $person->id)->sole();
            $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/checkIns', ['eventRegistrationId' => $registration->public_id, 'meetingId' => $meeting->public_id], $as)->assertStatus(201);
            $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', ['status' => 'completed'], $as)->assertStatus(200);
        }
        $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $this->assertTrue($this->stored(CertificationHolding::class)->where('person_id', $newcomer->id)->where('certification_id', $certification->id)->whereNull('revoked_at')->exists(), 'Completing the class grants its course\'s certification.');
        $this->assertSame($held, $this->stored(CertificationHolding::class)->where('person_id', $holder->id)->where('certification_id', $certification->id)->sole()->getAttributes(), 'The holding stands as it was.');
        $this->assertNotNull($this->stored(Registration::class)->where('event_id', $class->id)->where('person_id', $holder->id)->sole()->completion_took_effect_at, 'The completion stands.');
    }

    public function test_a_class_none_of_whose_hosts_can_teach_it_is_brought_as_a_draft_and_published_by_the_run_that_first_finds_one(): void
    {
        $source = $this->classSource();
        $title = 'Resin Casting '.$this->tail();
        [, $attendee] = $this->host($source);
        $hostReference = 'pe-later-'.$this->tail();
        $record = self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => $hostReference, ...self::registration(0, 're-1', $attendee)]);
        $this->held->hold($source->name(), $record);

        $first = $this->importFrom($source);

        $class = $this->broughtEvent($source, 'ev-1');
        $course = $this->madeCourse($source, $title);
        $this->assertSame([$course->key, EventState::Draft, []], [$class->course_id, $class->state(), $this->instructorKeys($class)]);
        $this->assertSame(1, $this->stored(Registration::class)->where('event_id', $class->id)->count(), 'Its registrations are brought.');
        $this->assertContains(['events', 'ev-1', EventImport::BROUGHT_AS_DRAFT, null], $this->differencesOf($first));
        $request = $this->waitingOn($this->stored(Course::class)->whereKey($course->key)->sole());
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ImportFields::instructorField(0) => $hostReference, ...self::registration(0, 're-1', $attendee)]));

        $second = $this->importFrom($source);

        $this->assertSame(EventState::Draft, $class->refresh()->state());
        $this->assertSame([['events', 'ev-1', EventImport::STILL_A_DRAFT, null]], array_values(array_filter($this->differencesOf($second), static fn (array $line): bool => $line[1] === 'ev-1')), 'One line, and nothing else of its hosts, though the source shows it to its admins alone.');

        $host = $this->people->withSignIn();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($source->recordId ?? throw new \LogicException('A source installed is on record.'), ImportLinkType::Person, $hostReference, $host->id));
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $this->stored(Course::class)->whereKey($course->key)->sole(), $host));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $record);

        $this->importFrom($source);

        $this->assertSame([EventState::Published, [$host->id]], [$class->refresh()->state(), $this->instructorKeys($class)]);
        $this->assertSame(1, $this->scheduledNotices($request), 'Published, the class tells the person waiting on its course.');
    }

    public function test_a_run_that_made_a_course_tells_each_holder_of_the_membership_role_with_the_count(): void
    {
        $notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $notifier);
        $holder = $this->people->person();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf(StartingRoles::MEMBERSHIP))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->grantRole($holder, $role, null, ActedBy::system()))));
        $source = $this->classSource();
        $this->held->hold($source->name(), self::eventRecord('ev-1', $this->moment(5), [ImportFields::TITLE => 'Screen Printing '.$this->tail()]));

        $this->importFrom($source);

        $told = array_values(array_filter($notifier->sent, static fn (array $sent): bool => $sent['key'] === ImportRecordsMadeNotices::RECORDS_MADE && $sent['target']->recipient->person?->id === $holder->id));
        $this->assertCount(1, $told);
        $values = $told[0]['target']->parameters;
        $this->assertSame(['0', '0', '1'], [$values[ImportRecordsMadeNotices::MADE_PLANS], $values[ImportRecordsMadeNotices::MADE_CERTIFICATIONS], $values[ImportRecordsMadeNotices::MADE_COURSES]]);
    }

    public function test_the_settings_are_checked_when_they_are_set(): void
    {
        $tail = $this->tail();
        $certification = $this->certification("Checked {$tail}");
        $category = $this->app->make(EventCategories::class)->create("Gatherings {$tail}");
        $checks = $this->app->make(SettingChecks::class);

        $this->assertNull($checks->problem(ImportSettings::GENERAL_EVENT_TAGS, ['Source' => ['Social Hour', 'Workday']]));
        $this->assertSame('The entry for Source names the tag workday twice.', $checks->problem(ImportSettings::GENERAL_EVENT_TAGS, ['Source' => ['Workday', ' workday']]));
        $this->assertNull($checks->problem(ImportSettings::GENERAL_EVENT_TITLES, ['Source' => ['Repair Night', 'Swap Meet']]));
        $this->assertSame('The entry for Source names the title repair-night! twice.', $checks->problem(ImportSettings::GENERAL_EVENT_TITLES, ['Source' => ['Repair Night', 'repair-night!']]));
        $this->assertNull($checks->problem(ImportSettings::COURSE_CERTIFICATION_MAP, ['Source' => ['Laser Class' => [$certification->public_id], 'Social' => []]]));
        $this->assertSame("The course certification map's entry for Source's title Laser names no certification here.", $checks->problem(ImportSettings::COURSE_CERTIFICATION_MAP, ['Source' => ['Laser' => ['AAAAAAAAAAAAAAAAAAAAAA']]]));
        $this->assertNull($checks->problem(ImportSettings::UNTAGGED_EVENT_CATEGORY, ['Source' => $category->public_id]));
        $this->assertSame('The entry for Source names no category in use here.', $checks->problem(ImportSettings::UNTAGGED_EVENT_CATEGORY, ['Source' => 'AAAAAAAAAAAAAAAAAAAAAA']));
    }

    /**
     * A source of the test's own that reads people, memberships and events, and gives outlines, no tag of
     * which marks a general event, so each event it gives that carries a tag is a class.
     */
    private function classSource(): InstalledPlugin
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        $this->markGeneralEventTags($source, []);

        return $source;
    }

    /**
     * An event as a source holds it in full: for everyone, both prices, a seat limit, one tag, and one
     * meeting of two hours.
     *
     * @param  string  $externalId  The source's id.
     * @param  CarbonImmutable  $start  Its meeting's start.
     * @param  array<string, string|int|bool|null>  $more  Fields that replace or add to these.
     */
    private static function eventRecord(string $externalId, CarbonImmutable $start, array $more = []): ImportedRecord
    {
        $fields = [
            ImportFields::TITLE => "Sample Class {$externalId}",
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
            ImportFields::tagField(0) => 'Class Topic',
        ];

        return new ImportedRecord(ImportType::Events, $externalId, array_filter([...$fields, ...$more], static fn (string|int|bool|null $value): bool => $value !== null));
    }

    /**
     * The fields of one registration the source holds for an event.
     *
     * @param  int  $index  Its place among the event's registrations.
     * @param  string  $externalId  The source's id for it.
     * @param  string  $personReference  The source's id for its person.
     * @return array<string, string|int|bool>
     */
    private static function registration(int $index, string $externalId, string $personReference): array
    {
        return [
            ImportFields::registrationField($index, ImportFields::REGISTRATION_ID) => $externalId,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_PERSON) => $personReference,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_GUESTS) => 0,
            ImportFields::registrationField($index, ImportFields::REGISTRATION_CANCELED) => false,
        ];
    }

    /**
     * A person here who signs in, linked to a source's person.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return array{0: Person, 1: string} The person, and the source's id for them.
     */
    private function host(InstalledPlugin $source): array
    {
        $person = $this->people->withSignIn();
        $reference = 'pe-'.$this->tail();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($source->recordId ?? throw new \LogicException('A source installed is on record.'), ImportLinkType::Person, $reference, $person->id));

        return [$person, $reference];
    }

    /**
     * A certification that never expires, granted by hand, that no course grants.
     *
     * @param  string  $name  Its name.
     */
    private function certification(string $name): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationDetails($name, '', null, null, Certification::RENEWAL_OPENS_DAYS, Certification::RENEWABLE_DAYS_AFTER_EXPIRY, [RenewalMethod::Grant], null, null));
    }

    /**
     * The course the import made for a title of a source, by its link.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $title  The title.
     */
    private function madeCourse(InstalledPlugin $source, string $title): CourseDetails
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Course->value)->where('source_reference', CourseNameMatch::normalized($title))->sole();

        return $this->app->make(CourseRepository::class)->getByKeys([$link->localId()])[$link->localId()] ?? throw new \LogicException('The course a link names is on record.');
    }

    /**
     * The event a source's record was brought as.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for it.
     */
    private function broughtEvent(InstalledPlugin $source, string $externalId): Event
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Event->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Event::class)->whereKey($link->event_id)->sole();
    }

    /**
     * The row keys of the people who teach an event.
     *
     * @param  Event  $event  The event.
     * @return list<int>
     */
    private function instructorKeys(Event $event): array
    {
        return array_map(static fn (Person $person): int => $person->id, $this->app->make(EventInstructors::class)->of([$event])[$event->id] ?? []);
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
     * A moment some days from now, at six in the evening in universal time, to the second.
     *
     * @param  int  $days  How many days on.
     */
    private function moment(int $days): CarbonImmutable
    {
        return CarbonImmutable::now()->utc()->addDays($days)->setTime(18, 0);
    }
}
