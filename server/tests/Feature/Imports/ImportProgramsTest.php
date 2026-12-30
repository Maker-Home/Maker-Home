<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Authorizer;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Certifications\CertificationRepository;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonAges;
use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionState;
use App\Models\Areas\Area;
use App\Models\Categories\Category;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\SessionRequests\SessionRequest;
use App\Models\Sessions\Session;
use App\Services\Categories\Categories;
use App\Services\Certifications\Certifications;
use App\Services\Imports\ImportComparison;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRecordsMadeNotices;
use App\Services\Imports\ProgramImport;
use App\Services\Imports\SessionImport;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantService;
use App\Services\Programs\ProgramInstructors;
use App\Services\SessionRequests\SessionRequests;
use App\Services\Sessions\SessionInstructors;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ProgramNameMatch;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Permissions\StartingRoles;
use App\Support\Programs\NewProgram;
use App\Support\SessionRequests\SessionRequestAsk;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use App\Support\Settings\SettingChecks;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\ProgramFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Roles\GrantsPermissions;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The programs the import makes from a source's events whose title names no program, with their instructors and
 * certifications (MIG-2, MIG-6, CERT-3, CERT-11).
 */
final class ImportProgramsTest extends ImportsTestCase
{
    use GrantsPermissions;

    public function test_an_event_whose_title_names_no_program_gets_a_program_made_from_its_facts(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $title = "Drill Press Orientation {$tail}";
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [
            ImportFields::TITLE => "  {$title} ",
            ImportFields::DESCRIPTION => 'Learn the laser cutter.',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_MEMBERS,
            ImportFields::tagField(0) => "Laser {$tail}",
            ImportFields::tagField(1) => "Sign-off {$tail}",
        ]));

        $run = $this->importFrom($source);

        $program = $this->madeProgram($source, $title);
        $level = $program->pricingLevels[0];
        $this->assertSame([$title, 'Learn the laser cutter.', 1, 1500, 2500, null, 12, ProgramAudience::Members, null], [
            $program->name, $program->description, count($program->pricingLevels), $level->memberPrice?->amount, $level->nonmemberPrice?->amount, $level->materialsFee, $program->seats, $program->whoCanCome->audience, $program->lengthSeconds,
        ]);
        $this->assertSame(["Laser {$tail}", "Sign-off {$tail}"], $this->stored(Category::class)->whereIn('id', $program->categoryKeys)->orderBy('name')->pluck('name')->all());
        $this->assertSame(2, $run->madeCount, 'The program and its class.');
        $shown = fn (int $amount): string => LedgerAmounts::words(new Money($amount, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)));
        $this->assertContains(['programs', 'ev-1', "This program was made from an event at the source and linked to its title: a member price of {$shown(1500)} and a nonmember price of {$shown(2500)}, 12 seats, ages 18 and up, categories Laser {$tail}, Sign-off {$tail}, no instructors, and it grants nothing.", null], $this->differencesOf($run));
        $this->assertSame(['Check its prices and seats, the ages it takes, what it grants, and who teaches it', 'here'], $this->stepOf($run, 'programs', 'ev-1'));
        $line = $this->entryOf($run, 'programs', 'ev-1');
        $this->assertSame([$title, PluginReferenceType::Program, $program->id, $title], [$line->name, $line->recordType, $line->record?->id->value, $line->record?->name], 'Its line names the program made.');
        $this->assertContains([ImportComparison::PROGRAMS_MADE, 1, 0], $this->comparison($run));
    }

    public function test_a_made_program_is_closed_to_each_age_band_under_18_and_open_to_18_and_over(): void
    {
        $source = $this->classSource();
        $title = 'Band Saw Basics '.$this->tail();
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title]));

        $this->importFrom($source);

        $expected = [];
        foreach ($this->app->make(PersonAges::class)->listBands() as $band) {
            $expected[$band->from] = $band->until !== null && $band->from < 18 ? AgeLine::NotAtAll : AgeLine::Alone;
        }
        $this->assertSame(2, count(array_filter($expected, static fn (AgeLine $line): bool => $line === AgeLine::NotAtAll)), 'Two bands under 18 by the settings.');
        $this->assertSame($expected, $this->madeProgram($source, $title)->whoCanCome->ageLines->all());
    }

    public function test_the_made_program_is_linked_to_the_title_as_compared_and_the_event_is_a_class_of_it_in_the_same_run(): void
    {
        $source = $this->classSource();
        $title = 'Intro to Riveting '.$this->tail();
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => $reference]));

        $this->importFrom($source);

        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Program->value)->sole();
        $this->assertSame(ProgramNameMatch::normalized($title), $link->source_reference);
        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame([$link->program_id, SessionState::Published, [$host->id]], [$session->program_id, $session->state(), $this->instructorKeys($session)]);
    }

    public function test_the_hosts_here_are_the_programs_instructors_holding_its_certification_for_teachers_and_a_host_nobody_here_is_left_off(): void
    {
        $source = $this->classSource();
        $title = 'Metal Lathe Basics '.$this->tail();
        [$host, $reference] = $this->host($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => 'pe-nobody', ImportFields::instructorField(1) => $reference]));

        $run = $this->importFrom($source);

        $program = $this->stored(Program::class)->whereKey($this->madeProgram($source, $title)->key)->sole();
        $teachers = $program->instructor_certification_id;
        $this->assertNotNull($teachers, 'Its certification for teachers is made with its first instructor.');
        $this->assertSame([$host->id], $this->stored(CertificationHolding::class)->where('certification_id', $teachers)->whereNull('revoked_at')->pluck('person_id')->all());
        $this->assertSame([GrantMethod::Import, null], $this->grantOf($teachers, $host), 'Granted as the import grants one, by nobody on record.');
        $this->assertSame(0, DB::table('certification_permissions')->where('certification_id', $teachers)->count(), 'It carries no permissions.');
        $lines = array_column($this->differencesOf($run), 2);
        $this->assertContains('This event\'s host pe-nobody is not a person here yet, so they are not named an instructor.', $lines);
        $this->assertNotEmpty(array_filter($lines, static fn (string $line): bool => str_contains($line, ', 1 instructor, their certification in no area, and it grants')));
    }

    public function test_later_events_of_the_title_are_classes_of_the_made_program_nothing_is_made_twice_and_a_new_host_is_added_to_its_list(): void
    {
        $source = $this->classSource();
        $title = 'Sewing Machine Basics '.$this->tail();
        [$first, $firstReference] = $this->host($source);
        $records = [
            self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => $firstReference]),
            self::sessionRecord('ev-2', $this->moment(6), [ImportFields::TITLE => mb_strtoupper($title), ImportFields::instructorField(0) => $firstReference]),
        ];
        $this->held->hold($source->name(), ...$records);
        $this->importFrom($source);
        [$second, $secondReference] = $this->host($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...[...$records, self::sessionRecord('ev-3', $this->moment(7), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => $secondReference])]);

        $later = $this->importFrom($source);

        $program = $this->madeProgram($source, $title);
        $this->assertSame(1, $this->stored(Program::class)->where('name', $title)->count(), 'One program of the title.');
        $this->assertSame(1, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Program->value)->count());
        foreach (['ev-1', 'ev-2', 'ev-3'] as $externalId) {
            $this->assertSame($program->key, $this->broughtSession($source, $externalId)->program_id, "{$externalId} is a class of it.");
        }
        $teachers = (int) $this->stored(Program::class)->whereKey($program->key)->value('instructor_certification_id');
        $holders = $this->stored(CertificationHolding::class)->where('certification_id', $teachers)->whereNull('revoked_at')->orderBy('id')->pluck('person_id')->all();
        $this->assertSame([$first->id, $second->id], $holders, 'The later run adds the new host to its list.');
        $this->assertSame([GrantMethod::Import, null], $this->grantOf($teachers, $second), 'Granted as the import grants one, by nobody on record.');
        $class = $this->stored(Program::class)->whereKey($program->key)->sole();
        $this->assertSame([$second->id], $this->app->make(ProgramInstructors::class)->activeOf($class, [$second]), 'Active for the program at once.');
        $this->assertSame([$second->id], $this->instructorKeys($this->broughtSession($source, 'ev-3')), 'Named on the later session.');
        $this->assertSame([$first->id], $this->instructorKeys($this->broughtSession($source, 'ev-1')));
        $this->assertContains([ImportComparison::PROGRAMS_MADE, 0, 0], $this->comparison($later));
    }

    public function test_a_program_a_person_made_beside_the_made_one_is_the_classs_program_and_two_leave_the_event_not_placed(): void
    {
        $source = $this->classSource();
        $title = 'Kiln Firing '.$this->tail();
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title]));
        $this->importFrom($source);
        $made = $this->madeProgram($source, $title);
        $programs = $this->app->make(ProgramFixture::class);
        $own = $programs->program(new NewProgram($title, 'A program a person made.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, [], ProgramType::ClassProgram));
        $this->held->hold($source->name(), self::sessionRecord('ev-2', $this->moment(6), [ImportFields::TITLE => $title]), self::sessionRecord('ev-3', $this->moment(7), [ImportFields::TITLE => $title]));

        $second = $this->importFrom($source);

        $this->assertSame([$own->id, $own->id], [$this->broughtSession($source, 'ev-2')->program_id, $this->broughtSession($source, 'ev-3')->program_id]);
        $this->assertSame([['programs', ProgramNameMatch::normalized($title), ProgramImport::MADE_BY_PERSON, null]], array_values(array_filter($this->differencesOf($second), static fn (array $line): bool => $line[2] === ProgramImport::MADE_BY_PERSON)), 'Listed once a run.');
        $this->assertSame(1, $this->stored(Program::class)->whereKey($made->key)->count());

        $programs->program(new NewProgram($title, 'Another a person made.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, [], ProgramType::ClassProgram));
        $this->held->hold($source->name(), self::sessionRecord('ev-4', $this->moment(8), [ImportFields::TITLE => $title]));

        $third = $this->importFrom($source);

        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'ev-4')->first(), 'Not placed: the class the import made of its title is to retire.');
        $this->assertContains(ProgramImport::SEVERAL, array_map(static fn (UnplacedEntry $entry): string => $entry->reason, $this->notPlacedOf($third)));
    }

    public function test_a_title_that_holds_a_programs_name_makes_a_program_of_type_event_of_its_own_and_is_listed(): void
    {
        $source = $this->classSource();
        $name = 'Shop Safety '.$this->tail();
        $this->app->make(ProgramFixture::class)->program(new NewProgram($name, 'A sample program.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, [], ProgramType::ClassProgram));
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => "{$name} - Evening"]));

        $run = $this->importFrom($source);

        $this->assertEventProgram($this->broughtSession($source, 'ev-1'));
        $this->assertSame(1, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Program->value)->count(), 'A program of type event of its own title, and no class.');
        $this->assertSame([['events', 'ev-1', "This event's title holds the name of the program {$name}. It was left an event of type Event.", null]], $this->eventDifferencesOf($run));
    }

    public function test_the_map_names_what_a_made_program_grants_as_drawn_one_it_cannot_take_is_listed_and_an_empty_entry_grants_nothing(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $named = $this->certification("Wood Shop {$tail}");
        $other = $this->app->make(ProgramFixture::class)->program(new NewProgram("Another Program {$tail}", 'A program a person made.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, [], ProgramType::ClassProgram));
        DB::transaction(function () use ($other, $named): void {
            $this->app->make(Certifications::class)->setGrantedByProgram($other->id, [$named->id], []);
        });
        $deleted = $this->certification("Old Saw {$tail}");
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->delete($deleted));
        $sameWords = $this->certification("Bandsaw {$tail}");
        $this->settings->set(ImportSettings::PROGRAM_CERTIFICATION_MAP, [$source->name() => ["table-saw class {$tail}" => [$named->public_id, $deleted->public_id], "BANDSAW {$tail}" => []]]);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => "Table Saw Class {$tail}"]), self::sessionRecord('ev-2', $this->moment(6), [ImportFields::TITLE => "Bandsaw {$tail}"]));

        $run = $this->importFrom($source);

        $this->assertSame($this->madeProgram($source, "Table Saw Class {$tail}")->key, $named->refresh()->program_id, 'Taken as drawn, from the program that granted it.');
        $this->assertContains(['programs', 'ev-1', "This program does not grant Old Saw {$tail}: the program certification map names it for its title, and it is deleted.", null], $this->differencesOf($run));
        $this->assertNull($sameWords->refresh()->program_id, 'An empty entry grants nothing, whatever the words.');
    }

    public function test_where_the_map_is_silent_the_one_certification_of_the_same_words_is_granted(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $certification = $this->certification("Orientation - Laser Cutter {$tail}");
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => "Laser Cutter {$tail} Orientation"]));

        $run = $this->importFrom($source);

        $this->assertSame($this->madeProgram($source, "Laser Cutter {$tail} Orientation")->key, $certification->refresh()->program_id);
        $this->assertNotEmpty(array_filter(array_column($this->differencesOf($run), 2), static fn (string $line): bool => str_contains($line, "and it grants Orientation - Laser Cutter {$tail}.")));
    }

    public function test_where_no_certification_or_two_are_the_same_words_the_program_grants_nothing_and_is_listed(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $first = $this->certification("Wood Shop {$tail} Basics");
        $second = $this->certification("Basics - Wood Shop {$tail}");
        $this->held->hold($source->name(), self::sessionRecord('ev-none', $this->moment(5), [ImportFields::TITLE => "Glass Fusing {$tail}"]), self::sessionRecord('ev-two', $this->moment(6), [ImportFields::TITLE => "Wood Shop Basics {$tail}"]));

        $run = $this->importFrom($source);

        $this->assertSame([null, null], [$first->refresh()->program_id, $second->refresh()->program_id]);
        $lines = $this->differencesOf($run);
        $this->assertContains(['programs', 'ev-none', "This program grants no certification, since no certification's name is the same words as its title. Name one in the program certification map or on the program.", null], $lines);
        $this->assertContains(['programs', 'ev-two', "This program grants no certification, since more than one certification's name is the same words as its title: Wood Shop {$tail} Basics, Basics - Wood Shop {$tail}. Name one in the program certification map or on the program.", null], $lines);
    }

    public function test_a_dry_run_makes_no_program_and_counts_and_lists_what_a_real_run_would(): void
    {
        $source = $this->classSource();
        $title = 'Soldering Basics '.$this->tail();
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title]));

        $run = $this->importFrom($source, dryRun: true);

        $this->assertSame(0, $this->stored(Program::class)->where('name', $title)->count());
        $this->assertSame(0, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->count());
        $this->assertSame(2, $run->madeCount);
        $this->assertContains([ImportComparison::PROGRAMS_MADE, 1, 0], $this->comparison($run));
        $this->assertNotEmpty(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === 'programs' && $line[1] === 'ev-1' && str_starts_with($line[2], 'This program was made from an event at the source')));
    }

    public function test_completing_a_class_of_a_made_program_grants_its_certification_and_one_held_already_is_refused_while_the_completion_stands(): void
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
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $start, [
            ImportFields::TITLE => "Metal Shop {$tail} Orientation",
            ImportFields::instructorField(0) => $hostReference,
            ...self::registration(0, 're-holder', $holderReference),
            ...self::registration(1, 're-newcomer', $newcomerReference),
        ]));
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-1');
        $admin = $this->people->withSignIn();
        $this->grantRoleWithEveryPermission($admin);
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->app->make(CallerFixture::class)->caller($admin));
        $as = ['Authorization' => 'Bearer '.$token];
        // The class has no place, so it would ask what the areas at the top list, which other tests leave;
        // this test is of what completing it grants, so it is held online, which asks no place's agreements.
        DB::transaction(function () use ($session): void {
            $stored = $this->stored(Session::class)->whereKey($session->id)->sole();
            $stored->forceFill(['place_type' => SessionPlaceType::Online->value, 'online_link' => 'https://meet.example.org/orientation', 'place_words' => null])->save();
        });
        $this->travelTo($session->starts_at);

        foreach ([$holder, $newcomer] as $person) {
            $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $person->id)->sole();
            $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/checkIns', ['registrationId' => $registration->public_id], $as)->assertStatus(201);
            $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$registration->public_id.'/completion', ['mark' => 'completed'], $as)->assertStatus(200);
        }
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $this->assertTrue($this->stored(CertificationHolding::class)->where('person_id', $newcomer->id)->where('certification_id', $certification->id)->whereNull('revoked_at')->exists(), 'Completing the class grants its program\'s certification.');
        $this->assertSame($held, $this->stored(CertificationHolding::class)->where('person_id', $holder->id)->where('certification_id', $certification->id)->sole()->getAttributes(), 'The holding stands as it was.');
        $this->assertNotNull($this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $holder->id)->sole()->completion_took_effect_at, 'The completion stands.');
    }

    public function test_a_class_with_no_registration_none_of_whose_hosts_can_teach_it_is_brought_as_a_draft_and_published_by_the_run_that_first_finds_one(): void
    {
        $source = $this->classSource();
        $title = 'Resin Casting '.$this->tail();
        $hostReference = 'pe-later-'.$this->tail();
        $record = self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => $hostReference]);
        $this->held->hold($source->name(), $record);

        $first = $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $program = $this->madeProgram($source, $title);
        $this->assertSame([$program->key, SessionState::Draft, []], [$session->program_id, $session->state(), $this->instructorKeys($session)]);
        $this->assertContains(['events', 'ev-1', SessionImport::BROUGHT_AS_DRAFT, null], $this->differencesOf($first));
        $request = $this->waitingOn($this->stored(Program::class)->whereKey($program->key)->sole());
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ImportFields::instructorField(0) => $hostReference]));

        $second = $this->importFrom($source);

        $this->assertSame(SessionState::Draft, $session->refresh()->state());
        $hostNote = "This event's host {$hostReference} is not a person here yet, so they are not named an instructor.";
        $this->assertSame([['events', 'ev-1', $hostNote, null], ['events', 'ev-1', SessionImport::STILL_A_DRAFT, null]], array_values(array_filter($this->differencesOf($second), static fn (array $line): bool => $line[1] === 'ev-1')), 'Its host\'s own note and the draft line, though the source shows it to its admins alone.');
        $note = $this->entryOf($second, 'events', 'ev-1', $hostNote);
        $draft = $this->entryOf($second, 'events', 'ev-1', SessionImport::STILL_A_DRAFT);
        $this->assertSame([["Link the host's record to a person here", null], [SessionImport::NAME_AN_INSTRUCTOR, ImportStepPlace::Here]], [[$note->step, $note->stepAt], [$draft->step, $draft->stepAt]], 'Each line names its own step.');

        $host = $this->people->withSignIn();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($source->recordId ?? throw new \LogicException('A source installed is on record.'), ImportLinkType::Person, $hostReference, $host->id));
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->stored(Program::class)->whereKey($program->key)->sole(), $host));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $record);

        $this->importFrom($source);

        $this->assertSame([SessionState::Published, [$host->id]], [$session->refresh()->state(), $this->instructorKeys($session)]);
        $this->assertSame(1, $this->scheduledNotices($request), 'Published, the class tells the person waiting on its program.');
    }

    public function test_a_class_the_source_holds_a_registration_for_is_published_with_no_instructor_over_or_not(): void
    {
        $source = $this->classSource();
        $title = 'Kiln Firing '.$this->tail();
        [, $attendee] = $this->host($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(-5), [ImportFields::TITLE => $title, ImportFields::instructorField(0) => 'pe-nobody-'.$this->tail(), ...self::registration(0, 're-1', $attendee)]));

        $run = $this->importFrom($source);

        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame([SessionState::Published, []], [$session->state(), $this->instructorKeys($session)], 'Published as the source shows it, with nobody named to teach it.');
        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $session->id)->count(), 'Its registrations are brought.');
        $this->assertContains(['events', 'ev-1', SessionImport::PUBLISHED_UNTAUGHT, null], $this->differencesOf($run));
    }

    public function test_a_draft_class_is_published_by_the_run_that_first_brings_a_registration_for_it(): void
    {
        $source = $this->classSource();
        $title = 'Glass Fusing '.$this->tail();
        [, $attendee] = $this->host($source);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title]));
        $this->importFrom($source);
        $session = $this->broughtSession($source, 'ev-1');
        $this->assertSame(SessionState::Draft, $session->state());
        $request = $this->waitingOn($this->stored(Program::class)->whereKey($session->program_id)->sole());
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => $title, ...self::registration(0, 're-1', $attendee)]));

        $this->importFrom($source);

        $this->assertSame([SessionState::Published, []], [$session->refresh()->state(), $this->instructorKeys($session)]);
        $this->assertSame(1, $this->scheduledNotices($request), 'Published, the class tells the person waiting on its program.');
    }

    public function test_the_one_off_publishes_each_imported_draft_class_that_holds_a_registration_once_and_its_dry_run_changes_nothing(): void
    {
        $source = $this->classSource();
        [, $attendee] = $this->host($source);
        $this->held->hold(
            $source->name(),
            self::sessionRecord('ev-1', $this->moment(-5), [ImportFields::TITLE => 'Lathe Basics '.$this->tail(), ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS, ...self::registration(0, 're-1', $attendee)]),
            self::sessionRecord('ev-2', $this->moment(-5), [ImportFields::TITLE => 'Mill Basics '.$this->tail(), ImportFields::AUDIENCE => ImportFields::AUDIENCE_ADMINS]),
        );
        $this->importFrom($source);
        $registered = $this->broughtSession($source, 'ev-1');
        $empty = $this->broughtSession($source, 'ev-2');
        $this->assertSame([SessionState::Draft, SessionState::Draft], [$registered->state(), $empty->state()]);
        $admin = $this->people->person();

        [$exit, $dry] = $this->runCommand('mh:oneoff:publish-registered-sessions');

        $this->assertSame(0, $exit, $dry);
        $this->assertStringContainsString($registered->public_id, $dry);
        $this->assertStringNotContainsString($empty->public_id, $dry, 'A draft that holds no registration is not one to publish.');
        $this->assertSame(SessionState::Draft, $registered->refresh()->state(), 'A dry run publishes nothing.');

        $this->runCommand('mh:oneoff:publish-registered-sessions', ['--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame([SessionState::Published, SessionState::Draft], [$registered->refresh()->state(), $empty->refresh()->state()]);
        $published = $registered->published_at;

        [, $again] = $this->runCommand('mh:oneoff:publish-registered-sessions', ['--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertStringNotContainsString($registered->public_id, $again, 'A second run finds it published.');
        $this->assertEquals($published, $registered->refresh()->published_at);
    }

    public function test_a_run_that_made_a_program_tells_each_holder_of_the_membership_role_with_the_count(): void
    {
        $notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $notifier);
        $holder = $this->people->person();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf(StartingRoles::MEMBERSHIP))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->grantRole($holder, $role, null, ActedBy::system()))));
        $source = $this->classSource();
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [ImportFields::TITLE => 'Screen Printing '.$this->tail()]));

        $this->importFrom($source);

        $told = array_values(array_filter($notifier->sent, static fn (array $sent): bool => $sent['key'] === ImportRecordsMadeNotices::RECORDS_MADE && $sent['target']->recipient->person?->id === $holder->id));
        $this->assertCount(1, $told);
        $values = $told[0]['target']->parameters;
        $this->assertSame(['0', '0', '1'], [$values[ImportRecordsMadeNotices::MADE_PLANS], $values[ImportRecordsMadeNotices::MADE_CERTIFICATIONS], $values[ImportRecordsMadeNotices::MADE_PROGRAMS]]);
    }

    public function test_the_certification_of_a_made_classs_teachers_starts_in_the_area_the_map_names_for_its_first_mapped_category(): void
    {
        $source = $this->classSource();
        $tail = $this->tail();
        $title = "Tube Bending {$tail}";
        $areas = $this->app->make(AreaFixture::class);
        $shop = $areas->area('Shop');
        $other = $areas->area('Other');
        [, $reference] = $this->host($source);
        $this->settings->set(ImportSettings::CATEGORY_AREA_MAP, [$source->name() => ["  welding {$tail}" => $shop->id, "Metal {$tail}" => $other->id, "Clay {$tail}" => null]]);
        $this->held->hold($source->name(), self::sessionRecord('ev-1', $this->moment(5), [
            ImportFields::TITLE => $title,
            ImportFields::tagField(0) => "Clay {$tail}",
            ImportFields::tagField(1) => "Welding {$tail}",
            ImportFields::tagField(2) => "Metal {$tail}",
            ImportFields::instructorField(0) => $reference,
        ]));

        $run = $this->importFrom($source);

        $teachers = $this->stored(Program::class)->whereKey($this->madeProgram($source, $title)->key)->value('instructor_certification_id');
        $this->assertSame($this->stored(Area::class)->where('public_id', $shop->id)->value('id'), $this->stored(Certification::class)->whereKey($teachers)->value('area_id'));
        $this->assertNotEmpty(array_filter(array_column($this->differencesOf($run), 2), static fn (string $line): bool => str_contains($line, ", 1 instructor, their certification in the area {$shop->name}, and it grants")));
    }

    public function test_the_settings_are_checked_when_they_are_set(): void
    {
        $tail = $this->tail();
        $certification = $this->certification("Checked {$tail}");
        $category = $this->app->make(Categories::class)->create("Gatherings {$tail}");
        $checks = $this->app->make(SettingChecks::class);

        $this->assertNull($checks->problem(ImportSettings::EVENT_TAGS, ['Source' => ['Social Hour', 'Workday']]));
        $this->assertSame('The entry for Source names the tag workday twice.', $checks->problem(ImportSettings::EVENT_TAGS, ['Source' => ['Workday', ' workday']]));
        $this->assertNull($checks->problem(ImportSettings::EVENT_TITLES, ['Source' => ['Repair Night', 'Swap Meet']]));
        $this->assertSame('The entry for Source names the title repair-night! twice.', $checks->problem(ImportSettings::EVENT_TITLES, ['Source' => ['Repair Night', 'repair-night!']]));
        $this->assertNull($checks->problem(ImportSettings::PROGRAM_CERTIFICATION_MAP, ['Source' => ['Laser Class' => [$certification->public_id], 'Social' => []]]));
        $this->assertSame("The program certification map's entry for Source's title Laser names no certification here.", $checks->problem(ImportSettings::PROGRAM_CERTIFICATION_MAP, ['Source' => ['Laser' => ['AAAAAAAAAAAAAAAAAAAAAA']]]));
        $area = $this->app->make(AreaFixture::class)->area();
        $this->assertNull($checks->problem(ImportSettings::CATEGORY_AREA_MAP, ['Source' => ['Welding' => $area->id, 'Clay' => null]]));
        $this->assertSame("The category area map's entry for Source's category Welding names no area in use here.", $checks->problem(ImportSettings::CATEGORY_AREA_MAP, ['Source' => ['Welding' => 'AAAAAAAAAAAAAAAAAAAAAA']]));
        $this->assertNull($checks->problem(ImportSettings::UNTAGGED_EVENT_CATEGORY, ['Source' => $category->public_id]));
        $this->assertSame('The entry for Source names no category in use here.', $checks->problem(ImportSettings::UNTAGGED_EVENT_CATEGORY, ['Source' => 'AAAAAAAAAAAAAAAAAAAAAA']));
    }

    /**
     * A source of the test's own that reads people, memberships and events, and gives outlines, no tag of
     * which marks an event of type Event, so each event it gives that carries a tag is a class.
     */
    private function classSource(): InstalledPlugin
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        $this->markEventTags($source, []);

        return $source;
    }

    /**
     * A session as a source holds it in full: for everyone, both prices, a seat limit, and one tag, two
     * hours long.
     *
     * @param  string  $externalId  The source's id.
     * @param  CarbonImmutable  $start  Its start.
     * @param  array<string, string|int|bool|null>  $more  Fields that replace or add to these.
     */
    private static function sessionRecord(string $externalId, CarbonImmutable $start, array $more = []): ImportedRecord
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
            ImportFields::tagField(0) => 'Class Topic',
        ];

        return new ImportedRecord(ImportType::Events, $externalId, array_filter([...$fields, ...$more], static fn (string|int|bool|null $value): bool => $value !== null));
    }

    /**
     * The fields of one registration the source holds for a session.
     *
     * @param  int  $index  Its place among the session's registrations.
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
     * A certification that never expires, granted by hand, that no program grants.
     *
     * @param  string  $name  Its name.
     */
    private function certification(string $name): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationDetails($name, '', null, null, Certification::RENEWAL_OPENS_DAYS, Certification::RENEWABLE_DAYS_AFTER_EXPIRY, [RenewalMethod::Grant], null, null));
    }

    /**
     * The program the import made for a title of a source, by its link.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $title  The title.
     */
    private function madeProgram(InstalledPlugin $source, string $title): ProgramDetails
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Program->value)->where('source_reference', ProgramNameMatch::normalized($title))->sole();

        return $this->app->make(ProgramRepository::class)->getByKeys([$link->localId()])[$link->localId()] ?? throw new \LogicException('The program a link names is on record.');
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
     * The row keys of the people who teach a session.
     *
     * @param  Session  $session  The session.
     * @return list<int>
     */
    private function instructorKeys(Session $session): array
    {
        return array_map(static fn (Person $person): int => $person->id, $this->app->make(SessionInstructors::class)->of([$session])[$session->id] ?? []);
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
     * A moment some days from now, at six in the evening in universal time, to the second.
     *
     * @param  int  $days  How many days on.
     */
    private function moment(int $days): CarbonImmutable
    {
        return CarbonImmutable::now()->utc()->addDays($days)->setTime(18, 0);
    }
}
