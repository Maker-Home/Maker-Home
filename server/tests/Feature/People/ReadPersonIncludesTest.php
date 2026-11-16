<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Enums\Notifications\Channel;
use App\Models\Agreements\Agreement;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Notifications\MessageRecords;
use App\Services\Notifications\PersonMessagesInclude;
use App\Services\People\PersonPossibleDuplicatesInclude;
use App\Support\Agreements\NewAgreement;
use App\Support\Api\Caller;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\People\NewPerson;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Database\Fixtures\CallerFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person's read takes `include` (docs/design.md API-25, R577, R578, R579, R602): each include is given
 * to the callers its permission reaches for that person, left out of everything for the others, and held
 * back where only a role whose powers are not live gives it; each is its list's first page, which its
 * list goes on from; each costs no more than it states; a call with three counts once; and an admin's
 * reading names what it was given.
 */
final class ReadPersonIncludesTest extends PeopleOperationsTestCase
{
    /** Every include of a person, as a caller names them. */
    private const string ALL = 'messages,agreements,possibleDuplicates';

    public function test_without_include_no_answer_carries_the_three_fields_and_nothing_of_an_include_is_read(): void
    {
        $person = $this->person();
        $this->messages($person, 2);
        $admin = $this->signedIn($this->admin());

        $plain = null;
        $statements = $this->statementsOn(['messages', 'agreement'], function () use ($person, $admin, &$plain): void {
            $plain = $this->read($person, $admin)->assertStatus(200);
        });
        $this->assertInstanceOf(TestResponse::class, $plain);
        $row = $this->callOperation('GET', '/api/v1/people?search='.rawurlencode($person->name), headers: $admin)->assertStatus(200);
        $changed = $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['phone' => '+1 813 555 0142'], $admin)->assertStatus(200);

        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $plain->json(), "The read without include carries no {$field}.");
            $this->assertArrayNotHasKey($field, (array) $changed->json(), "A write's answer carries no {$field}.");
            $this->assertArrayNotHasKey($field, (array) $row->json('items.0'), "A row of the list carries no {$field}.");
        }
        $this->assertSame($person->public_id, $row->json('items.0.id'), 'The row looked at is the person\'s.');
        $this->assertSame(0, $statements, 'Nothing of the messages or the agreements is read without include.');
    }

    public function test_a_name_not_declared_a_repeat_a_blank_and_a_trailing_comma_are_malformed_and_not_found_from_a_caller_who_may_not_see_the_person(): void
    {
        $person = $this->person();
        $own = $this->signedIn($person);
        $stranger = $this->signedIn($this->person());
        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId().'?include=messages', headers: $stranger)->assertStatus(404);

        foreach (['photos', 'messages,messages', '', 'messages,', 'messages,,agreements', 'Messages'] as $bad) {
            $this->read($person, $own, $bad)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['include']]]);
            $hidden = $this->read($person, $stranger, $bad)->assertStatus(404);
            $this->assertSame($missing->json(), $hidden->json(), "A stranger who sends include={$bad} is answered as for nobody.");
        }
        $this->assertSame([], $this->read($person, $own, 'agreements,messages')->assertStatus(200)->json('includeWaiting'), 'Names in any order are taken.');
    }

    public function test_the_person_and_their_personal_token_are_given_their_messages_and_agreements(): void
    {
        $person = $this->person();
        $this->messages($person, 1);

        foreach ([TokenScope::Everything, TokenScope::PersonalToken] as $scope) {
            $answer = $this->read($person, $this->signedIn($person, $scope), self::ALL)->assertStatus(200);

            $this->assertSame(['messages', 'agreements'], $answer->json('includable'), $scope->value);
            $this->assertSame(['messages', 'agreements'], array_keys((array) $answer->json('included')), $scope->value);
            $this->assertSame([], $answer->json('includeWaiting'), $scope->value);
            $this->assertCount(1, (array) $answer->json('included.messages.items'));
        }
    }

    public function test_a_payer_and_another_adult_of_the_household_are_given_none_and_a_guardian_the_agreements(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());

        foreach ([[$payer, $adult], [$adult, $payer]] as [$caller, $subject]) {
            $answer = $this->read($subject, $this->signedIn($caller), self::ALL)->assertStatus(200);
            $this->assertSame([[], [], []], [$answer->json('includable'), (array) $answer->json('included'), $answer->json('includeWaiting')]);
            $this->assertStringContainsString('"included":{}', (string) $answer->getContent(), 'Nothing given is an empty object.');
        }
        $byGuardian = $this->read($minor, $this->signedIn($payer), self::ALL)->assertStatus(200);
        $this->assertSame(['agreements'], $byGuardian->json('includable'));
        $this->assertSame(['agreements'], array_keys((array) $byGuardian->json('included')));
    }

    public function test_a_caller_who_may_not_see_the_person_is_answered_not_found_with_or_without_include(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $stranger = $this->person();
        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId().'?include='.self::ALL, headers: $this->signedIn($stranger))->assertStatus(404);

        foreach (['a stranger' => [$stranger, $payer], 'a young person of the household' => [$minor, $adult], 'their child' => [$minor, $payer], 'a guardian of another' => [$guardian, $minor]] as $case => [$caller, $subject]) {
            $this->assertSame($missing->json(), $this->read($subject, $this->signedIn($caller), self::ALL)->assertStatus(404)->json(), $case);
            $this->read($subject, $this->signedIn($caller))->assertStatus(404);
        }
    }

    public function test_an_admin_is_given_each_include_by_its_own_permission(): void
    {
        $person = $this->person();
        $everything = $this->read($person, $this->signedIn($this->admin()), self::ALL)->assertStatus(200);
        $members = $this->read($person, $this->signedIn($this->staff(Level::View)), self::ALL)->assertStatus(200);

        $this->assertSame(['messages', 'agreements', 'possibleDuplicates'], $everything->json('includable'));
        $this->assertSame(['messages', 'agreements', 'possibleDuplicates'], array_keys((array) $everything->json('included')));
        $this->assertSame(['agreements', 'possibleDuplicates'], $members->json('includable'), 'A role of the members area alone gives no messages.');
        $this->assertSame(['agreements', 'possibleDuplicates'], array_keys((array) $members->json('included')));
    }

    public function test_an_admin_whose_powers_are_not_live_is_given_what_a_relationship_gives_and_waits_for_what_only_a_role_gives(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $this->asSomeone(fn (): mixed => $this->app->make(SystemAdmins::class)->make($guardian));
        $notLive = $this->notLive($guardian);

        $named = $this->read($minor, $notLive, self::ALL)->assertStatus(200);
        $some = $this->read($minor, $notLive, 'agreements')->assertStatus(200);

        $this->assertSame(['agreements'], array_keys((array) $named->json('included')));
        $this->assertSame(['messages', 'agreements', 'possibleDuplicates'], $named->json('includable'));
        $this->assertSame(['messages', 'possibleDuplicates'], $named->json('includeWaiting'), 'Only a role gives these, and its powers are not live.');
        $this->assertSame([], $some->json('includeWaiting'), 'One not named does not wait.');
    }

    public function test_a_key_is_given_each_include_by_its_grant_and_none_waits(): void
    {
        $person = $this->person();
        $key = $this->key([Permission::MembersPersonView, Permission::MembersAgreementView]);

        $answer = $this->read($person, $key, self::ALL)->assertStatus(200);

        $this->assertSame(['agreements'], $answer->json('includable'));
        $this->assertSame(['agreements'], array_keys((array) $answer->json('included')));
        $this->assertSame([], $answer->json('includeWaiting'));
    }

    public function test_each_include_is_its_lists_first_page_at_its_size_and_its_cursor_goes_on_in_the_list(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $this->messages($person, 12);
        $this->lookAlikes($person, 12);
        $this->agreements(2);
        $admin = $this->signedIn($this->admin());

        $read = $this->read($person, $admin, self::ALL)->assertStatus(200);

        foreach (['messages' => 'messages', 'possibleDuplicates' => 'possibleDuplicates'] as $include => $path) {
            $list = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/'.$path.'?limit=10', headers: $admin)->assertStatus(200);
            $this->assertSame($list->json('items'), $read->json('included.'.$include.'.items'), "{$include} is the list's first page of ten.");
            $this->assertCount(10, (array) $read->json('included.'.$include.'.items'));
            $next = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/'.$path.'?cursor='.$read->json('included.'.$include.'.nextCursor'), headers: $admin)->assertStatus(200);
            $this->assertCount(2, (array) $next->json('items'), "{$include}'s cursor goes on in its list.");
            $this->assertNull($next->json('nextCursor'));
        }
        $agreements = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/agreements', headers: $admin)->assertStatus(200);
        $this->assertSame($agreements->json('items'), $read->json('included.agreements.items'), 'The agreements are the list\'s own default page.');
    }

    public function test_each_include_runs_no_more_statements_than_it_states_whatever_the_number_of_records(): void
    {
        $person = $this->person();
        $caller = $this->readyCaller($person);
        $includes = [
            'messages' => $this->app->make(PersonMessagesInclude::class),
            'agreements' => $this->app->make(PersonAgreementsInclude::class),
            'possibleDuplicates' => $this->app->make(PersonPossibleDuplicatesInclude::class),
        ];
        $this->messages($person, 10);
        $this->agreements(10);
        $this->lookAlikes($person, 10);
        $few = array_map(fn (object $include): int => $this->statementsOf(fn (): object => $include->give($person, $caller)), $includes);
        $this->messages($person, 190);
        $this->agreements(50);
        $this->lookAlikes($person, 190);
        $many = array_map(fn (object $include): int => $this->statementsOf(fn (): object => $include->give($person, $caller)), $includes);

        $this->assertSame($few, $many, 'Ten records and two hundred cost the same.');
        foreach ($includes as $name => $include) {
            $this->assertLessThanOrEqual($include->statements(), $many[$name], "{$name} runs no more than it states.");
            $this->assertGreaterThan(0, $many[$name], "{$name} was measured.");
        }
    }

    public function test_finding_a_persons_look_alikes_costs_the_same_with_three_contact_points_and_thirty(): void
    {
        $include = $this->app->make(PersonPossibleDuplicatesInclude::class);
        $kept = $this->contactable();
        $caller = $this->readyCaller($kept);
        $this->merge($kept, 1);
        $this->assertSame(4, $this->pointsOf($kept), 'Their own email and phone, and the email and phone of one merged in.');
        $three = $this->statementsOf(fn (): object => $include->give($kept, $caller));
        $this->merge($kept, 13);
        $this->assertSame(30, $this->pointsOf($kept));

        $thirty = $this->statementsOf(fn (): object => $include->give($kept, $caller));
        $page = $include->give($kept, $caller);

        $this->assertSame($three, $thirty);
        $this->assertLessThanOrEqual($include->statements(), $thirty);
        $this->assertNotInstanceOf(Refusal::class, $page);
    }

    public function test_an_admin_s_reading_names_what_was_included_and_the_person_s_own_is_not_recorded(): void
    {
        $person = $this->person();
        $admin = $this->admin();

        $this->read($person, $this->signedIn($admin), 'possibleDuplicates,messages')->assertStatus(200);
        $this->read($person, $this->signedIn($person), self::ALL)->assertStatus(200);

        $reads = DB::table('audit_entries')->where('kind', 'sensitiveRead')->where('record_public_id', $person->public_id)->get();
        $this->assertCount(1, $reads);
        $read = $reads->first();
        $this->assertNotNull($read);
        $this->assertSame($admin->public_id, $read->actor_person_id);
        $changes = json_decode((string) $read->changes, true);
        $this->assertIsArray($changes);
        $this->assertSame([['field' => 'included', 'after' => 'messages,possibleDuplicates']], array_map(static fn (array $change): array => ['field' => $change['field'] ?? null, 'after' => $change['after'] ?? null], $changes));
    }

    public function test_a_call_with_three_includes_counts_once_against_the_limit(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignedInMember), 1);
        $person = $this->person();
        $as = $this->signedIn($person);

        $this->read($person, $as, self::ALL)->assertStatus(200);
        $this->read($person, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_the_answer_with_includes_is_not_stored_along_the_way(): void
    {
        $person = $this->person();

        $this->assertSame('no-store', $this->read($person, $this->signedIn($person), self::ALL)->assertStatus(200)->headers->get('Cache-Control'));
    }

    /**
     * Read a person, with `include` where it is given.
     *
     * @param  Person  $person  Whom.
     * @param  array<string, string>  $headers  Who calls.
     * @param  ?string  $include  What `include` sends; null sends none.
     * @return TestResponse<Response>
     */
    private function read(Person $person, array $headers, ?string $include = null): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.($include === null ? '' : '?include='.$include), headers: $headers);
    }

    /**
     * Some messages to a person, recorded as the notifications part records one.
     *
     * @param  Person  $person  Whom.
     * @param  int  $count  How many.
     */
    private function messages(Person $person, int $count): void
    {
        $records = $this->app->make(MessageRecords::class);
        $this->asSomeone(function () use ($records, $person, $count): void {
            for ($made = 0; $made < $count; $made++) {
                $records->record('security.roleGiven', Recipient::person($person), Channel::Email, new Destination('sample@example.org', null, null), [], 'sample-'.$this->ids->next()->value);
            }
        });
    }

    /**
     * Some agreements, none of which holds a membership.
     *
     * @param  int  $count  How many.
     */
    private function agreements(int $count): void
    {
        $book = $this->app->make(AgreementBook::class);
        for ($made = 0; $made < $count; $made++) {
            $agreement = $this->asSomeone(fn (): Agreement|Refusal => DB::transaction(fn (): Agreement|Refusal => $book->create(new NewAgreement('sample'.bin2hex(random_bytes(5)), 'A sample agreement', 'The text.', false, null))));
            $this->assertInstanceOf(Agreement::class, $agreement);
        }
    }

    /**
     * People who share a person's address messages go to.
     *
     * @param  Person  $person  Whom they look like.
     * @param  int  $count  How many.
     */
    private function lookAlikes(Person $person, int $count): void
    {
        $records = $this->app->make(PersonRecords::class);
        $email = $records->email($person)?->value;
        $this->assertIsString($email);
        $this->asSomeone(function () use ($records, $email, $count): void {
            for ($made = 0; $made < $count; $made++) {
                $records->create(new NewPerson(name: 'Sample Look-alike '.$this->ids->next()->value, email: $email));
            }
        });
    }

    /**
     * A person with an email address and a phone number of their own.
     */
    private function contactable(): Person
    {
        return $this->asSomeone(fn (): Person => $this->app->make(PersonRecords::class)->create(new NewPerson(
            name: 'Sample Kept '.$this->ids->next()->value,
            email: 'kept-'.$this->ids->next()->value.'@example.org',
            phone: '+1 813 555 '.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT),
        )));
    }

    /**
     * Merge people with an email address and a phone number each into a person, so their contact points
     * move to them.
     *
     * @param  Person  $kept  The person kept.
     * @param  int  $count  How many are merged in.
     */
    private function merge(Person $kept, int $count): void
    {
        $merger = $this->app->make(PersonMerger::class);
        for ($made = 0; $made < $count; $made++) {
            $merged = $this->contactable();
            $result = $this->asSomeone(fn (): Person|Refusal => $merger->merge($kept, $merged));
            $this->assertInstanceOf(Person::class, $result);
        }
    }

    /**
     * How many contact points a person has.
     *
     * @param  Person  $person  The person.
     */
    private function pointsOf(Person $person): int
    {
        return count($this->app->make(PersonRecords::class)->contactPoints($person));
    }

    /**
     * An admin who may see everything, with what the permission function reads of them read once, as
     * the layer has read it by the time a read's controller runs.
     *
     * @param  Person  $person  The person the call is about.
     */
    private function readyCaller(Person $person): Caller
    {
        $admin = $this->admin();
        $caller = $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->caller($admin));
        $this->app->make(PermissionAnswer::class)->visibleClasses($caller, $person->publicId());

        return $caller;
    }

    /**
     * How many statements a piece of work ran.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
    }

    /**
     * How many statements a piece of work ran that name any of some tables.
     *
     * @param  list<string>  $tables  The start of each table's name.
     * @param  \Closure(): void  $work  The work.
     */
    private function statementsOn(array $tables, \Closure $work): int
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use ($tables, &$count): void {
            foreach ($tables as $table) {
                if (str_contains($query->sql, '"'.$table)) {
                    $count++;

                    return;
                }
            }
        });
        $work();

        return $count;
    }

    /**
     * The header of a person signed in with roles whose powers are not live in the session: no second
     * factor was proven.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    private function notLive(Person $person): array
    {
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->caller($person, TokenScope::Everything, secondFactor: false)));

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * An integration key given some permissions.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        $maker = $this->admin();
        $made = $this->asSomeone(fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, $permissions, null, null, $maker->publicId())));
        $token = $this->ids->next()->value;
        $this->callers->accept($token, new Caller(CredentialKind::IntegrationKey, integrationKeyId: $made->key->publicId()));

        return ['Authorization' => 'Bearer '.$token];
    }
}
