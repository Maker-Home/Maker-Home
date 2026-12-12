<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Http\Requests\People\ChangePersonDateOfBirthRequest;
use App\Http\Requests\People\ChangePersonRequest;
use App\Http\Requests\People\MergePeopleRequest;
use App\Http\Requests\People\MergePeopleWithSignInRequest;
use App\Http\Requests\People\SetPersonLegalNameRequest;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\People\NewPerson;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * An integration key acts within its maker's authority (docs/design.md API-22, PRM-7, PRM-10, MEM-13,
 * MEM-14): where a person is refused an act on their own record, a key is refused that act on its maker's
 * record, with the same refusal the maker gets: changing the date of birth, saving the stated age, changing
 * a legal name an ID check locked, and merging the record with one that holds a permission the maker lacks,
 * with or without its sign-in, the maker followed to the record kept where they were merged. The same key does each on another person's record. A person's
 * own refusal is unchanged.
 */
final class KeyMakersOwnRecordTest extends KeyActsTestCase
{
    /** What the key, and its maker, are given. */
    private const array CORRECTS = [Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPersonEdit, Permission::MembersPersonMerge, Permission::MembersPersonMergeWithSignIn];

    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ChangePersonDateOfBirthRequest::class, ChangePersonRequest::class, SetPersonLegalNameRequest::class, MergePeopleRequest::class, MergePeopleWithSignInRequest::class];
    }

    public function test_a_key_is_refused_its_makers_date_of_birth_and_changes_anothers(): void
    {
        $made = $this->key(self::CORRECTS);
        $maker = $this->makerOf($made);
        $other = $this->people->person();
        $before = $this->fresh($maker)->date_of_birth;

        $this->dateOfBirth($maker, $this->as($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')
            ->assertJsonPath('error.message', 'You cannot change your own date of birth. Another admin does.');
        $this->assertEquals($before, $this->fresh($maker)->date_of_birth);
        $this->dateOfBirth($other, $this->as($made))->assertStatus(200)->assertJsonPath('dateOfBirth', now()->subYears(30)->format('Y-m-d'));
    }

    public function test_a_key_is_refused_its_makers_stated_age_and_saves_anothers(): void
    {
        $made = $this->key(self::CORRECTS);
        $maker = $this->makerOf($made);
        $other = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(4))));

        $this->statedAge($maker, $this->as($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')
            ->assertJsonPath('error.message', 'You cannot save your own age. Another admin does.');
        $this->statedAge($other, $this->as($made))->assertStatus(200);
    }

    public function test_a_key_is_refused_its_makers_locked_legal_name_and_changes_anothers(): void
    {
        $made = $this->key(self::CORRECTS);
        $maker = $this->makerOf($made);
        $other = $this->people->person();
        $checker = $this->people->person();
        foreach ([$maker, $other] as $checked) {
            $this->app->make(IdentityChecks::class)->record($checked, IdentityDocumentType::DrivingLicense, ActedBy::person($checker));
        }

        $this->legalName($maker, $this->as($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')
            ->assertJsonPath('error.message', 'You can\'t change your own legal name after your ID check. Another admin can.');
        $this->assertNotSame('Changed Name', $this->fresh($maker)->legal_name);
        $this->legalName($other, $this->as($made))->assertStatus(200)->assertJsonPath('legalName', 'Changed Name');
    }

    public function test_a_key_is_refused_a_merge_of_its_makers_record_and_merges_two_others(): void
    {
        $made = $this->key(self::CORRECTS);
        $maker = $this->makerOf($made);
        $other = $this->people->person();
        $this->grantPermissionsTo($other, [Permission::EventsCheckInTabletView]);

        $this->merge($maker, $other, $this->as($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')
            ->assertJsonPath('error.message', 'You cannot merge your own record with one that has permissions you lack. Another admin does.');
        $this->merge($other, $maker, $this->as($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->callOperation('POST', '/api/v1/people/'.$other->public_id.'/mergeWithSignIn', ['mergedPersonId' => $maker->public_id, 'keepSignInOfPersonId' => $other->public_id], $this->withTagOf('/api/v1/people/'.$other->public_id, $this->as($made)))
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertNull($this->fresh($maker)->merged_into_person_id);
        $this->assertNull($this->fresh($other)->merged_into_person_id);

        $first = $this->people->person();
        $second = $this->people->person();
        $this->merge($first, $second, $this->as($made))->assertStatus(200);
        $this->assertSame($first->id, $this->fresh($second)->merged_into_person_id);
    }

    public function test_a_key_whose_maker_was_merged_is_refused_the_record_kept(): void
    {
        $made = $this->key(self::CORRECTS);
        $maker = $this->makerOf($made);
        $kept = $this->people->person();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $maker));
        $other = $this->people->person();
        $this->grantPermissionsTo($other, [Permission::EventsCheckInTabletView]);

        $this->merge($kept, $other, $this->as($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->dateOfBirth($kept, $this->as($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
    }

    public function test_a_key_whose_maker_is_gone_is_answerable_to_nobody_and_refuses_no_record_as_its_makers(): void
    {
        $made = $this->key(self::CORRECTS);
        $maker = $this->makerOf($made);
        $gone = $this->app->make(PublicIdGenerator::class)->next()->value;
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($made, $gone): void {
                DB::table('integration_keys')->where('id', $made->key->id)->update(['made_by_person' => $gone]);
            });
            $key = $this->stored(IntegrationKey::class)->whereKey($made->key->id)->sole();
            $responsible = $this->app->make(ResponsiblePerson::class);

            $this->assertNull($responsible->of(ActedBy::key($key)), 'A key whose maker is not on file answers to nobody.');
            $this->assertFalse($responsible->is(ActedBy::key($key), $maker->id), 'So no record is refused to it as its maker\'s.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_persons_own_record_is_refused_as_before(): void
    {
        [$admin, $as] = $this->signedIn(self::CORRECTS);
        $other = $this->people->person();
        $this->grantPermissionsTo($other, [Permission::EventsCheckInTabletView]);

        $this->dateOfBirth($admin, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->merge($admin, $other, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->dateOfBirth($other, $as)->assertStatus(200);
    }

    /**
     * The headers of a key's call.
     *
     * @param  MadeKey  $made  The key.
     * @return array<string, string>
     */
    private function as(MadeKey $made): array
    {
        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * Change a person's date of birth through the API.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function dateOfBirth(Person $person, array $headers): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/dateOfBirth', ['dateOfBirth' => now()->subYears(30)->format('Y-m-d')], $this->withTagOf('/api/v1/people/'.$person->public_id, $headers));
    }

    /**
     * Save a person's stated age through the API.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function statedAge(Person $person, array $headers): TestResponse
    {
        return $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['statedAge' => 'adult'], $this->withTagOf('/api/v1/people/'.$person->public_id, $headers));
    }

    /**
     * Change a person's legal name, with a reason, through the API.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function legalName(Person $person, array $headers): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/legalName', ['legalName' => 'Changed Name', 'reason' => 'Name changed at marriage.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $headers));
    }

    /**
     * Merge one person into another through the API.
     *
     * @param  Person  $kept  The record kept.
     * @param  Person  $merged  The record merged.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function merge(Person $kept, Person $merged, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merge', ['mergedPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, $headers));
    }

    /**
     * A person as stored now.
     *
     * @param  Person  $person  The person.
     */
    private function fresh(Person $person): Person
    {
        return $this->stored(Person::class)->whereKey($person->id)->sole();
    }
}
