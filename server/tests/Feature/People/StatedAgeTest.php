<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\People\ChangePersonRequest;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\People\StatedAgeColumn;
use App\Support\Api\Caller;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Database\Fixtures\CallerFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\People\ChargedPeople;

/**
 * The age saved on a person whose date of birth is not known (docs/design.md AGR-8, MEM-22, PRM-10):
 * changePerson takes `statedAge` from a caller who may correct the record, as a date of birth is changed,
 * saves it, clears it, and announces it; refuses it beside a date of birth, on the caller's own record,
 * without the permission and while the import source is in charge. A person answers it to whoever sees
 * their age, and to nobody else. While its migration is pending, it is refused and every person reads as
 * before.
 */
final class StatedAgeTest extends PeopleOperationsTestCase
{
    public function test_an_admin_who_corrects_records_saves_and_clears_it_and_it_is_announced(): void
    {
        $person = $this->noAge();
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));

        $this->state($person, 'under18', $as)->assertStatus(200)->assertJsonPath('statedAge', 'under18')->assertJsonPath('dateOfBirth', null);
        $this->assertSame('under18', $this->fresh($person)->stated_age);
        $this->state($person, 'adult', $as)->assertStatus(200)->assertJsonPath('statedAge', 'adult');
        $this->state($person, null, $as)->assertStatus(200)->assertJsonPath('statedAge', null);
        $this->assertNull($this->fresh($person)->stated_age);
        $this->state($person, 'teenager', $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $changes = array_filter($this->hooks->announced, static fn (array $one): bool => $one[0] === HookName::PersonUpdated && $one[1]['personId'] === $person->public_id);
        $this->assertSame([['statedAge'], ['statedAge'], ['statedAge']], array_values(array_map(static fn (array $one): array => $one[2], $changes)));
    }

    public function test_an_admin_whose_powers_are_not_live_is_asked_for_the_second_factor(): void
    {
        $person = $this->noAge();
        $guardian = $this->staff(self::everyPermissionOf([Area::Members]));
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(GuardianshipRepository::class)->addPlanChild($guardian, $person)));
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->caller($guardian, TokenScope::Everything, false)));

        $this->state($person, 'adult', ['Authorization' => 'Bearer '.$token])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertNull($this->fresh($person)->stated_age);
    }

    public function test_it_is_refused_beside_a_date_of_birth_on_the_callers_own_record_without_the_permission_and_while_the_import_is_in_charge(): void
    {
        $charged = $this->noAge();
        $this->swap(ContactDetailsOwnership::class, new ChargedPeople([$charged->id]));
        $born = $this->person();
        $editor = $this->staff(self::everyPermissionOf([Area::Members]));
        $as = $this->signedIn($editor);
        $refused = $this->state($born, 'adult', $as)->assertStatus(422)->assertJsonPath('error.code', 'dateOfBirthOnRecord')->assertJsonPath('error.fields.statedAge', 'The date of birth is on record.');
        $this->assertSame("{$born->display_name}'s date of birth is on record, so their age is worked out from it.", $refused->json('error.message'));

        $person = $this->noAge();
        $this->state($person, 'adult', $this->signedIn($person))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.dateOfBirth.edit');
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['displayName' => 'Shown Name', 'statedAge' => 'adult'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($person)))->assertStatus(403);
        $this->assertSame($person->display_name, $this->fresh($person)->display_name, 'Nothing sent beside it changed.');

        $own = $this->noAge();
        $this->grantRoleTo($own, $this->role(self::everyPermissionOf([Area::Members])));
        $this->state($own, 'adult', $this->signedIn($own))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->state($charged, 'adult', $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');

        $this->assertSame(0, $this->stored(Person::class)->whereKey([$born->id, $person->id, $own->id, $charged->id])->whereNotNull('stated_age')->count(), 'Nothing refused is saved.');
    }

    public function test_it_is_shown_to_whoever_sees_the_persons_age_and_to_nobody_else(): void
    {
        $person = $this->noAge();
        $this->state($person, 'under18', $this->signedIn($this->staff(self::everyPermissionOf([Area::Members]))))->assertStatus(200);

        $this->read($person, $this->signedIn($person))->assertJsonPath('statedAge', 'under18');
        $this->read($person, $this->signedIn($this->staff(self::everyPermissionOf([Area::Members]))))->assertJsonPath('statedAge', 'under18');
        $guardian = $this->person();
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(GuardianshipRepository::class)->addPlanChild($guardian, $person)));
        $this->read($person, $this->signedIn($guardian))->assertJsonMissingPath('statedAge')->assertJsonMissingPath('dateOfBirth');
    }

    public function test_while_its_migration_is_pending_it_is_refused_and_a_person_reads_as_before(): void
    {
        $person = $this->noAge();
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE people DROP COLUMN stated_age');
            });
            $this->swap(StatedAgeColumn::class, new StatedAgeColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(PersonRepository::class);

            $this->state($person, 'adult', $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->read($person, $as)->assertJsonPath('statedAge', null);
            $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['displayName' => 'Changed While Pending'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('displayName', 'Changed While Pending');
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_guard_keeps_a_yes_and_asks_again_after_a_no(): void
    {
        $kept = new StatedAgeColumn($this->app->make(ConnectionResolverInterface::class));
        $this->assertTrue($kept->isThere());
        DB::beginTransaction();
        try {
            $window = $this->app->make(MigrationWindow::class);
            $window->during(static function (): void {
                DB::statement('ALTER TABLE people DROP COLUMN stated_age');
            });
            $asked = new StatedAgeColumn($this->app->make(ConnectionResolverInterface::class));

            $this->assertTrue($kept->isThere(), 'A yes is kept, since a migration is never taken back.');
            $this->assertFalse($asked->isThere());
            $window->during(static function (): void {
                DB::statement('ALTER TABLE people ADD COLUMN stated_age text NULL');
            });
            $this->assertTrue($asked->isThere(), 'A no is asked again.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A person with no date of birth.
     */
    private function noAge(): Person
    {
        return $this->asSomeone(fn (): Person => $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(4)))));
    }

    /**
     * Save, or clear, the age a person is said to be.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $statedAge  `adult`, `under18`, or null to clear it.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function state(Person $person, ?string $statedAge, array $as): TestResponse
    {
        $response = $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['statedAge' => $statedAge], $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
        $this->app->forgetInstance(ChangePersonRequest::class);

        return $response;
    }

    /**
     * Read a person.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(Person $person, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
    }
}
