<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\CallerIdentifier;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Programs\ProgramInstructors;
use App\Services\Sessions\SessionInstructors;
use App\Services\Tasks\Details\GuardianMissing;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\People\NewPerson;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\RegistrationsTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\MemoryLogger;
use Tests\Support\People\ChargedPeople;

/**
 * A person gives their own date of birth once, on their profile, where none is on record (docs/design.md
 * PRM-10, PRM-15, MEM-2, AGE-1): through the one setter of a person's date of birth, built in for the person
 * alone. Nobody gives it for them, a guardian, a payer, another adult of the household, an instructor, a holder
 * of every permission but the one that corrects it and a key on its maker's record included. Once on record it
 * is not changed or removed by the person, a date against the age group a plan added them in or against a saved
 * age is refused, and the value is in no answer to anyone else, no audit entry, no hook and no log line. What
 * follows from it follows by itself. The whole set, since it writes one of the private fields no permission
 * loosens; two sends at once are in {@see PersonCheckRacesTest}.
 */
final class OwnDateOfBirthTest extends RegistrationsTestCase
{
    public function test_the_person_gives_their_own_signed_in_and_by_a_personal_token(): void
    {
        $adult = $this->noAge();
        [, $signedIn] = $this->signedIn(person: $adult);
        $day = $this->day(30);
        $given = $this->send($adult, $day, $signedIn)->assertStatus(200)->assertJsonPath('dateOfBirth', $day)->assertJsonPath('under18', false);
        $this->assertSame('no-store', $given->headers->get('Cache-Control'));
        $this->assertSame($day, $this->fresh($adult)->date_of_birth);

        $young = $this->noAge();
        [, $token] = $this->signedInWithPersonalToken(person: $young);
        $this->send($young, $this->day(15), $token)->assertStatus(200)->assertJsonPath('dateOfBirth', $this->day(15))->assertJsonPath('under18', true);
    }

    public function test_nobody_but_the_person_gives_it(): void
    {
        $family = $this->family();
        $instructor = $this->people->person();
        $session = $this->twoPriceClass();
        $this->registrations->byAdmin($session, $family['adult'], $this->people->person());
        $this->registrations->byAdmin($session, $family['child'], $this->people->person());
        $this->teach($session, $instructor);
        [, $allButTheEdit] = $this->signedIn(array_values(array_filter(self::everyPermissionARoleCanBeGranted(), static fn (Permission $permission): bool => $permission !== Permission::MembersDateOfBirthEdit)));
        $maker = $this->noAge();
        $this->grantPermissionsTo($maker, self::everyPermissionARoleCanBeGranted());

        $tries = [
            'a guardian for their child' => [$family['child'], $this->headersOf($family['guardian']), 403],
            'the payer, for a child' => [$family['child'], $this->headersOf($family['payer']), 403],
            'the payer, for an adult' => [$family['adult'], $this->headersOf($family['payer']), 403],
            'another adult of the household' => [$family['adult'], $this->headersOf($family['otherAdult']), 403],
            'an instructor' => [$family['adult'], $this->headersOf($instructor), 403],
            'a member who is none of these' => [$family['adult'], $this->headersOf($this->people->person()), 403],
            'every permission but the edit one' => [$family['adult'], $allButTheEdit, 403],
            'a key on its maker\'s record' => [$maker, $this->keyOf($maker), 422],
        ];
        foreach ($tries as $who => [$person, $as, $status]) {
            $this->send($person, $this->day(30), $as)->assertStatus($status);
            $this->assertNull($this->fresh($person)->date_of_birth, $who);
        }
    }

    public function test_it_is_given_once(): void
    {
        $person = $this->noAge();
        [, $as] = $this->signedIn(person: $person);
        $day = $this->day(30);
        $this->send($person, null, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')->assertJsonPath('error.message', 'You can\'t remove your own date of birth. An admin can.');
        $this->send($person, $day, $as)->assertStatus(200);
        $entries = $this->entriesOf($person);
        $hooks = count($this->personHooksOf($person));

        $this->send($person, $this->day(31), $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')->assertJsonPath('error.message', 'You can\'t change your own date of birth once it is on record. An admin can correct it.');
        $this->send($person, null, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->send($person, $day, $as)->assertStatus(200)->assertJsonPath('dateOfBirth', $day);

        $this->assertSame($day, $this->fresh($person)->date_of_birth);
        $this->assertSame($entries, $this->entriesOf($person), 'The same day again writes nothing.');
        $this->assertCount($hooks, $this->personHooksOf($person));
    }

    public function test_each_refusal(): void
    {
        $person = $this->noAge();
        [, $as] = $this->signedIn(person: $person);
        $tomorrow = $this->people->bornYearsAgo(0)->modify('+1 day')->format('Y-m-d');
        $this->send($person, $tomorrow, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['dateOfBirth']]]);
        $path = '/api/v1/people/'.$person->public_id;
        $this->callOperation('PUT', $path.'/dateOfBirth', ['dateOfBirth' => $this->day(30)], $as)->assertStatus(428);
        $stale = $this->withTagOf($path, $as);
        $this->app->make(PersonRepository::class)->setLegalName($this->fresh($person), 'Sample Changed '.bin2hex(random_bytes(3)));
        $this->callOperation('PUT', $path.'/dateOfBirth', ['dateOfBirth' => $this->day(30)], $stale)->assertStatus(412);
        $this->assertNull($this->fresh($person)->date_of_birth);

        $charged = $this->noAge();
        $this->swap(ContactDetailsOwnership::class, new ChargedPeople([$charged->id]));
        $this->send($charged, $this->day(30), $this->headersOf($charged))->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->app->forgetInstance(ContactDetailsOwnership::class);

        $child = $this->onPlan($this->noAge(), 0);
        $this->send($child, $this->day(30), $this->headersOf($child))->assertStatus(422)->assertJsonPath('error.code', 'ageBandMismatch')
            ->assertJsonPath('error.message', 'That date of birth doesn\'t match the age group you were added to your plan in. Ask an admin to add your date of birth.')->assertJsonStructure(['error' => ['fields' => ['dateOfBirth']]]);
        $adult = $this->onPlan($this->noAge(), 18);
        $this->send($adult, $this->day(10), $this->headersOf($adult))->assertStatus(422)->assertJsonPath('error.code', 'ageBandMismatch');
        $this->send($adult, $this->day(18), $this->headersOf($adult))->assertStatus(200)->assertJsonPath('dateOfBirth', $this->day(18));

        $statedYoung = $this->stated($this->noAge(), 'under18');
        $this->send($statedYoung, $this->day(30), $this->headersOf($statedYoung))->assertStatus(409)->assertJsonPath('error.code', 'dateOfBirthConflict')
            ->assertJsonPath('error.message', 'That date of birth doesn\'t match the age on your record. Ask an admin to add your date of birth.')->assertJsonStructure(['error' => ['fields' => ['dateOfBirth']]]);
        $statedAdult = $this->stated($this->noAge(), 'adult');
        $this->send($statedAdult, $this->day(10), $this->headersOf($statedAdult))->assertStatus(409)->assertJsonPath('error.code', 'dateOfBirthConflict');
        $this->send($statedAdult, $this->day(30), $this->headersOf($statedAdult))->assertStatus(200);

        foreach ([$charged, $child, $statedYoung] as $refused) {
            $this->assertNull($this->fresh($refused)->date_of_birth);
        }
    }

    public function test_nothing_of_the_value_reaches_anyone_else(): void
    {
        $family = $this->family();
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        // The hooks are recorded where the ledger's base gave them to the outbox of the run.
        $this->swap(HookAnnouncer::class, $this->hooks);
        $day = $this->day(10);

        $this->send($family['child'], $day, $this->headersOf($family['child']))->assertStatus(200);

        foreach (['guardian' => $family['child'], 'payer' => $family['child'], 'otherAdult' => $family['child']] as $who => $read) {
            $response = $this->callOperation('GET', '/api/v1/people/'.$read->public_id, headers: $this->headersOf($family[$who]))->assertStatus(200);
            $response->assertJsonMissingPath('dateOfBirth')->assertJsonMissingPath('under18');
        }
        $this->callOperation('GET', '/api/v1/people/'.$family['child']->public_id, headers: $this->headersOf($this->people->person()))->assertStatus(403);
        [, $viewer] = $this->signedIn([Permission::MembersPersonView]);
        $this->callOperation('GET', '/api/v1/people/'.$family['child']->public_id, headers: $viewer)->assertStatus(200)->assertJsonPath('dateOfBirth', $day);

        $hooks = $this->personHooksOf($family['child']);
        $this->assertCount(1, $hooks);
        $this->assertSame(['dateOfBirth'], $hooks[0]['fields']);
        $this->assertStringNotContainsString($day, json_encode($hooks, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($day, json_encode($log->entries(), JSON_THROW_ON_ERROR), 'No log line holds it.');
    }

    public function test_the_audit_entry_names_the_operation_the_person_and_the_field_and_not_the_value(): void
    {
        $person = $this->noAge();
        $day = $this->day(30);
        $entries = $this->entriesOf($person);

        $this->send($person, $day, $this->headersOf($person))->assertStatus(200);

        $this->assertSame($entries + 1, $this->entriesOf($person));
        $entry = DB::table('audit_entries')->where('record_public_id', $person->public_id)->where('action', 'updated')->sole();
        $this->assertSame('changePersonDateOfBirth', $entry->operation_id);
        $this->assertSame($person->public_id, $entry->actor_person_id);
        $this->assertStringContainsString('dateOfBirth', (string) $entry->changes);
        $this->assertStringNotContainsString($day, (string) $entry->changes);
    }

    public function test_a_record_that_holds_the_person_a_child_is_not_typed_into_an_adult(): void
    {
        $this->travelTo($this->today->subDay()->setTime(12, 0));
        $grown = $this->onPlan($this->noAge(), 16);
        $this->travelTo($this->today->setTime(12, 0));
        $this->send($grown, $this->day(18), $this->headersOf($grown))->assertStatus(422)->assertJsonPath('error.code', 'ageBandMismatch')
            ->assertJsonPath('error.message', 'That date of birth doesn\'t match your record. Ask an admin to add your date of birth.')->assertJsonStructure(['error' => ['fields' => ['dateOfBirth']]]);
        $this->assertNull($this->fresh($grown)->date_of_birth, 'Nothing is written.');

        $tied = $this->noAge();
        // A guardian tied while the record said nothing of the age, as the import brings one.
        $guardian = $this->people->person(45);
        DB::transaction(static fn (): bool => (new Guardianship(['guardian_person_id' => $guardian->id, 'person_id' => $tied->id]))->save());
        $this->send($tied, $this->day(30), $this->headersOf($tied))->assertStatus(422)->assertJsonPath('error.code', 'ageBandMismatch');
        $this->assertNull($this->fresh($tied)->date_of_birth);

        $child = $this->onPlan($this->noAge(), 0);
        $this->send($child, $this->day(10), $this->headersOf($child))->assertStatus(200)->assertJsonPath('dateOfBirth', $this->day(10))->assertJsonPath('under18', true);
    }

    public function test_a_narrowed_personal_token_and_a_links_token_are_refused(): void
    {
        $person = $this->noAge();
        ['headers' => $narrowed] = $this->callers->withPersonalToken($person, [TokenScope::MembersRead]);
        $this->send($person, $this->day(30), $narrowed)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $scripted = new ScriptedCallerIdentifier;
        $scripted->accept('linkToken', new Caller(CredentialType::Link, $person->publicId(), $this->ids->next(), [TokenScope::PayLink]));
        $this->swap(CallerIdentifier::class, $scripted);
        $this->send($person, $this->day(30), ['Authorization' => 'Bearer linkToken'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $this->assertNull($this->fresh($person)->date_of_birth);
    }

    public function test_what_follows_follows_by_itself(): void
    {
        $family = $this->family();
        $read = fn (): TestResponse => $this->callOperation('GET', '/api/v1/people/'.$family['payer']->public_id, headers: $this->headersOf($family['adult']));
        $read()->assertStatus(200);
        $this->send($family['adult'], $this->day(15), $this->headersOf($family['adult']))->assertStatus(200);
        $this->assertNotSame(200, $read()->status(), 'A date of birth under 18 recorded, they see what a person under 18 sees.');

        $young = $this->noAge();
        $this->fixture->inGoodStanding(null, $young);
        $taskList = $this->app->make(GuardianMissing::class);
        $this->assertNull($taskList->find($young->publicId()));
        $this->send($young, $this->day(15), $this->headersOf($young))->assertStatus(200);
        $this->assertNotNull($taskList->find($young->publicId()), 'A person now under 18 with no guardian is in the list by itself.');
    }

    public function test_a_holder_of_the_edit_permission_is_as_before(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersDateOfBirthEdit]);
        $other = $this->people->person();

        $this->send($other, $this->day(40), $as)->assertStatus(200)->assertJsonPath('dateOfBirth', $this->day(40));
        $this->send($other, null, $as)->assertStatus(200)->assertJsonPath('dateOfBirth', null);
        $this->assertNotNull($admin->date_of_birth);
        $this->send($admin, $this->day(41), $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
    }

    /**
     * Give a person's date of birth through the API, with the record's tag the caller reads.
     *
     * @param  Person  $person  The person named.
     * @param  ?string  $day  The day, `Y-m-d`; null for none.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function send(Person $person, ?string $day, array $as): TestResponse
    {
        $path = '/api/v1/people/'.$person->public_id;

        return $this->callOperation('PUT', $path.'/dateOfBirth', ['dateOfBirth' => $day], $this->withTagOf($path, $as));
    }

    /**
     * The headers of a person signed in.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    private function headersOf(Person $person): array
    {
        return $this->signedIn(person: $person)[1];
    }

    /**
     * The day a person of an age was born, `Y-m-d`.
     *
     * @param  int  $age  Their age today.
     */
    private function day(int $age): string
    {
        return $this->people->bornYearsAgo($age)->format('Y-m-d');
    }

    /**
     * A person with no date of birth.
     */
    private function noAge(): Person
    {
        return $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(4))));
    }

    /**
     * A person with an age saved on the record through its audited model.
     *
     * @param  Person  $person  The person.
     * @param  string  $statedAge  `adult` or `under18`.
     */
    private function stated(Person $person, string $statedAge): Person
    {
        DB::transaction(static function () use ($person, $statedAge): void {
            $person->setAttribute('stated_age', $statedAge);
            $person->save();
        });

        return $this->fresh($person);
    }

    /**
     * A person added in an age band to the household of a new payer, from today.
     *
     * @param  Person  $person  The person.
     * @param  int  $ageBand  The age the band starts at.
     */
    private function onPlan(Person $person, int $ageBand): Person
    {
        $payer = $this->people->person(40);
        $households = $this->app->make(HouseholdRepository::class);
        $household = $households->create($payer);
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue($households->addToPlan($household, $person, $ageBand, ActedBy::person($payer)));

        return $person;
    }

    /**
     * A household whose payer added a child and an adult, neither with a date of birth on record, with another
     * adult of the household who has one, and a guardian of the child who is not the payer.
     *
     * @return array{payer: Person, child: Person, adult: Person, otherAdult: Person, guardian: Person}
     */
    private function family(): array
    {
        $payer = $this->people->person(40);
        $households = $this->app->make(HouseholdRepository::class);
        $household = $households->create($payer);
        $this->assertInstanceOf(Household::class, $household);
        $child = $this->noAge();
        $adult = $this->noAge();
        $otherAdult = $this->people->person(38);
        $this->assertTrue($households->addToPlan($household, $child, 0, ActedBy::person($payer)));
        $this->assertTrue($households->add($household, $adult));
        $this->assertTrue($households->add($household, $otherAdult));
        $guardian = $this->people->person(45);
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($guardian, $child));

        return ['payer' => $payer, 'child' => $child, 'adult' => $adult, 'otherAdult' => $otherAdult, 'guardian' => $guardian];
    }

    /**
     * Make a person an instructor of a class: of its program, and of the class.
     *
     * @param  Session  $session  The class.
     * @param  Person  $instructor  The person.
     */
    private function teach(Session $session, Person $instructor): void
    {
        $program = $this->stored(Program::class)->whereKey($session->program_id)->sole();
        $this->app->make(ProgramInstructors::class)->add(null, $program, $instructor);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$instructor]));
    }

    /**
     * The header of an integration key a person makes, given every permission a role can be given.
     *
     * @param  Person  $maker  Who makes it, holding those permissions.
     * @return array<string, string>
     */
    private function keyOf(Person $maker): array
    {
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), self::everyPermissionARoleCanBeGranted(), null, null, $maker->publicId()));

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * The audit entries of a person's record.
     *
     * @param  Person  $person  The person.
     */
    private function entriesOf(Person $person): int
    {
        return DB::table('audit_entries')->where('record_public_id', $person->public_id)->count();
    }

    /**
     * The `person.updated` hooks announced about a person, each with the fields it names.
     *
     * @param  Person  $person  The person.
     * @return list<array{about: array<string, mixed>, fields: list<string>}>
     */
    private function personHooksOf(Person $person): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$hook, $facts, $fields]) {
            if ($hook === HookName::PersonUpdated && ($facts['personId'] ?? null) === $person->public_id) {
                $about[] = ['about' => $facts, 'fields' => $fields];
            }
        }

        return $about;
    }

    /**
     * A person read again from the database.
     *
     * @param  Person  $person  The person as the test holds them.
     */
    private function fresh(Person $person): Person
    {
        return $this->stored(Person::class)->whereKey($person->id)->firstOrFail();
    }
}
