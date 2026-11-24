<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\People\ChangePersonDateOfBirthRequest;
use App\Http\Requests\People\ChangePersonRequest;
use App\Http\Requests\People\MergePeopleRequest;
use App\Http\Requests\People\MergePeopleWithSignInRequest;
use App\Http\Requests\People\SetPersonLegalNameRequest;
use App\Http\Requests\People\SuspendPersonRequest;
use App\Models\People\Person;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * The writes of a person take the person's tag (docs/design.md API-26, MEM-10, MEM-13, MEM-14), the clock
 * stopped: each is refused without it and from a tag another's change moved past, with nothing written and no
 * audit entry, and taken from the tag the read gives, answering the person with their new tag. A merge is
 * guarded by the person it keeps. A personal token and an integration key are held to it as a person is. No
 * caller writes a person they may not read: a write of a person is given only to a caller who sees their name
 * (R129), and a caller not shown the person's age is refused it as malformed. A membership or a charge of the person leaves the tag, as their standing and balance are worked out
 * at each read.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PersonTagsTest extends KeyActsTestCase
{
    use GuardedWrites;

    /** @var ?array<string, string> The headers of the other admin, who changes a person meanwhile. */
    private ?array $other = null;

    /** What the caller who reads and writes people holds. */
    private const array WRITER = [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonMerge, Permission::MembersPersonMergeWithSignIn];

    /**
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ChangePersonRequest::class, ChangePersonDateOfBirthRequest::class, SetPersonLegalNameRequest::class, SuspendPersonRequest::class, MergePeopleRequest::class, MergePeopleWithSignInRequest::class];
    }

    public function test_each_write_of_a_person_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::WRITER);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn(self::WRITER);

        $this->assertWeakAndAnyRefused($this->writes()['changePerson'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->withPersonalToken(self::WRITER);
        $key = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink]);

        $this->assertGuardedFor($this->writes()['changePerson'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['changePerson'], ['MH-Integration-Key' => $key->text->text()], 'An integration key');
    }

    public function test_a_caller_not_shown_a_persons_age_is_refused_it_and_the_age_kept(): void
    {
        $key = ['MH-Integration-Key' => $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit])->text->text()];
        $person = $this->people->person();
        $read = '/api/v1/people/'.$person->public_id;
        $born = $person->date_of_birth;

        $this->callOperation('PATCH', $read, ['statedAge' => 'adult'], $this->withTagOf($read, $key))->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['statedAge']]]);
        $this->callOperation('PUT', $read.'/dateOfBirth', ['dateOfBirth' => '1980-02-03'], $this->withTagOf($read, $key))->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['dateOfBirth']]]);
        $this->assertSame($born, $this->stored(Person::class)->whereKey($person->id)->sole()->date_of_birth);
    }

    public function test_a_caller_who_may_not_save_an_age_is_told_the_permission_before_whether_they_are_shown_it(): void
    {
        $key = ['MH-Integration-Key' => $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink])->text->text()];
        $person = $this->people->person();
        $read = '/api/v1/people/'.$person->public_id;

        $this->callOperation('PATCH', $read, ['statedAge' => 'adult'], $this->withTagOf($read, $key))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.correct');
        $this->assertNull($this->stored(Person::class)->whereKey($person->id)->sole()->stated_age);
    }

    public function test_a_membership_and_a_charge_of_the_person_leave_the_tag(): void
    {
        [, $as] = $this->signedIn([...self::WRITER, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);
        $changes = [
            'a membership' => fn (Person $person): mixed => $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $person),
            'a charge' => fn (Person $person): mixed => $this->app->make(LedgerFixture::class)->invoice($person),
        ];

        foreach ($changes as $name => $change) {
            $person = $this->people->person();
            $read = '/api/v1/people/'.$person->public_id;
            $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
            $change($person);
            $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

            $this->assertNotEquals([$before->json('standing'), $before->json('balance')], [$after->json('standing'), $after->json('balance')], "{$name} shows");
            $this->assertSame($before->json('etag'), $after->json('etag'), "{$name} leaves the tag");
        }
    }

    /**
     * Each guarded write of a person, on a person of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $person = fn (): string => '/api/v1/people/'.$this->people->person()->public_id;
        // The person merged in is made with the person kept, so making them is no entry of the merge's own.
        $merged = [];
        $kept = function (bool $signsIn) use (&$merged): string {
            $read = '/api/v1/people/'.($signsIn ? $this->people->withSignIn() : $this->people->person())->public_id;
            $merged[$read] = $this->people->person()->public_id;

            return $read;
        };

        return [
            'changePerson' => $this->write($person, fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['phone' => '+15555550142'], $headers)),
            'setPersonLegalName' => $this->write($person, fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/legalName', ['legalName' => 'Corrected Name'], $headers)),
            'changePersonDateOfBirth' => $this->write($person, fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/dateOfBirth', ['dateOfBirth' => '1980-02-03'], $headers)),
            'suspendPerson' => $this->write($person, fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/suspend', ['reason' => 'Left the door propped open.'], $headers)),
            'reinstatePerson' => $this->write(fn (): string => '/api/v1/people/'.$this->people->suspended()->public_id, fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/reinstate', headers: $headers)),
            'mergePeople' => $this->write(fn (): string => $kept(false), function (string $read, array $headers) use (&$merged): TestResponse {
                // A refused merge leaves the person merged in as they were, for the next one.
                return $this->callOperation('POST', $read.'/merge', ['mergedPersonId' => $merged[$read]], $headers);
            }),
            'mergePeopleWithSignIn' => $this->write(fn (): string => $kept(true), function (string $read, array $headers) use (&$merged): TestResponse {
                return $this->callOperation('POST', $read.'/mergeWithSignIn', ['mergedPersonId' => $merged[$read], 'keepSignInOfPersonId' => basename($read)], $headers);
            }),
        ];
    }

    /**
     * A write of a person: another admin renames the person meanwhile, and what is stored is the person's row,
     * their suspensions and who was merged into them.
     *
     * @param  \Closure(): string  $record  Makes the person, and gives their read.
     * @param  \Closure(string, array<string, string>): TestResponse<Response>  $write  The write.
     * @return array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}
     */
    private function write(\Closure $record, \Closure $write): array
    {
        $other = $this->other ??= $this->signedIn(self::WRITER)[1];

        return [
            'record' => $record,
            'write' => $write,
            'meanwhile' => function (string $read) use ($other): void {
                $this->callOperation('PATCH', $read, ['displayName' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $other))->assertStatus(200);
            },
            'stored' => static function (string $read): array {
                $id = (int) DB::table('people')->where('public_id', basename($read))->value('id');

                return [
                    (array) DB::table('people')->where('id', $id)->first(),
                    DB::table('suspensions')->where('person_id', $id)->get()->map(static fn (object $row): array => (array) $row)->all(),
                    DB::table('people')->where('merged_into_person_id', $id)->count(),
                ];
            },
        ];
    }
}
