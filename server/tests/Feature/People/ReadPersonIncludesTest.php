<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\Notifications\Channel;
use App\Models\Documents\Document;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\IdentityChecks\PersonIdentityChecksInclude;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Notifications\MessageRecords;
use App\Services\Notifications\PersonMessagesInclude;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\RateLimits\RateLimitSettings;
use Database\Fixtures\CallerFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;

/**
 * A person's read takes `include` (docs/design.md API-25, R577, R578, R579, R602): each include is given
 * to the callers its permission reaches for that person, left out of everything for the others, and held
 * back where only a role whose powers are not live gives it; each is its list's first page, which its
 * list goes on from; each costs no more than it states; a call with both counts once; and an admin's
 * reading names what it was given. The people a person looks like are no include: they are a list of
 * their own alone. The sign-in sessions and the personal tokens are given only to a caller shown the
 * person's private class, as their lists are.
 */
final class ReadPersonIncludesTest extends PeopleOperationsTestCase
{
    /** Every include of a person, as a caller names them. */
    private const string ALL = 'messages,agreements,identityChecks';

    /** The includes of a person that are the first page of one of their lists drawn on the person's page. */
    private const array LISTS = ['recurringItems', 'signInSessions', 'personalTokens', 'badgeEnrollments', 'registrations', 'noShows'];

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
        $row = $this->callOperation('GET', '/api/v1/people?search='.rawurlencode($person->display_name), headers: $admin)->assertStatus(200);
        $changed = $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['phone' => '+1 813 555 0142'], $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))->assertStatus(200);

        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $plain->json(), "The read without include carries no {$field}.");
            $this->assertArrayNotHasKey($field, (array) $changed->json(), "A write's answer carries no {$field}.");
            $this->assertArrayNotHasKey($field, (array) $row->json('items.0'), "A row of the list carries no {$field}.");
        }
        $this->assertSame($person->public_id, $row->json('items.0.id'), 'The row looked at is the person\'s.');
        $this->assertSame(0, $statements, 'Nothing of the messages or the agreements is read without include.');
    }

    public function test_a_name_not_declared_a_repeat_a_blank_and_a_trailing_comma_are_malformed_and_refused_to_a_caller_who_may_not_see_the_person(): void
    {
        $person = $this->person();
        $own = $this->signedIn($person);
        $stranger = $this->signedIn($this->person());
        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId().'?include=messages', headers: $stranger)->assertStatus(403);

        foreach (['photos', 'possibleDuplicates', 'messages,possibleDuplicates', 'messages,messages', '', 'messages,', 'messages,,agreements', 'Messages'] as $bad) {
            $this->read($person, $own, $bad)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['include']]]);
            $hidden = $this->read($person, $stranger, $bad)->assertStatus(403);
            $this->assertSame($missing->json(), $hidden->json(), "A stranger who sends include={$bad} is answered as for nobody.");
        }
        $this->assertSame([], $this->read($person, $own, 'agreements,messages')->assertStatus(200)->json('includeWaiting'), 'Names in any order are taken.');
    }

    public function test_the_person_and_their_personal_token_are_given_the_same_includes(): void
    {
        $person = $this->person();
        $this->messages($person, 1);

        foreach (['a browser' => $this->signedIn($person), 'a personal token' => $this->signedInWithPersonalToken($person)] as $who => $headers) {
            $response = $this->read($person, $headers, self::ALL)->assertStatus(200);

            $this->assertSame(['messages', 'agreements', 'identityChecks', 'affiliations', 'accessCards', 'certificationHoldings', 'recurringItems', 'signInSessions', 'personalTokens', 'badgeEnrollments', 'registrations', 'violations'], $response->json('includable'), $who);
            $this->assertSame(['messages', 'agreements', 'identityChecks'], array_keys((array) $response->json('included')), $who);
            $this->assertSame([], $response->json('includeWaiting'), $who);
            $this->assertCount(1, (array) $response->json('included.messages.items'));
        }
    }

    public function test_a_payer_and_another_adult_are_offered_what_their_relationship_gives_and_a_guardian_the_agreements(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());

        foreach ([[$payer, $adult, ['recurringItems', 'registrations']], [$adult, $payer, ['certificationHoldings', 'recurringItems', 'registrations']]] as [$caller, $subject, $offered]) {
            $response = $this->read($subject, $this->signedIn($caller), self::ALL)->assertStatus(200);
            $this->assertSame([$offered, [], []], [$response->json('includable'), (array) $response->json('included'), $response->json('includeWaiting')], 'Each is offered what its list gives them, and neither the sign-in, whose private class they are not shown.');
            $this->assertStringContainsString('"included":{}', (string) $response->getContent(), 'Nothing given is an empty object.');
        }
        $byGuardian = $this->read($minor, $this->signedIn($payer), self::ALL)->assertStatus(200);
        $this->assertSame(['agreements', 'recurringItems', 'registrations', 'violations'], $byGuardian->json('includable'));
        $this->assertSame(['agreements'], array_keys((array) $byGuardian->json('included')));
    }

    public function test_a_caller_who_may_not_see_the_person_is_refused_with_or_without_include(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $stranger = $this->person();
        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId().'?include='.self::ALL, headers: $this->signedIn($stranger))->assertStatus(403);

        foreach (['a stranger' => [$stranger, $payer], 'a young person of the household' => [$minor, $adult], 'their child' => [$minor, $payer], 'a guardian of another' => [$guardian, $minor]] as $case => [$caller, $subject]) {
            $this->assertSame($missing->json(), $this->read($subject, $this->signedIn($caller), self::ALL)->assertStatus(403)->json(), $case);
            $this->read($subject, $this->signedIn($caller))->assertStatus(403);
        }
    }

    public function test_an_admin_is_given_each_include_by_its_own_permission(): void
    {
        $person = $this->person();
        $everything = $this->read($person, $this->signedIn($this->admin()), self::ALL)->assertStatus(200);
        $members = $this->read($person, $this->signedIn($this->staff([Permission::MembersPersonView, Permission::MembersAgreementSignatureView, Permission::MembersIdentityCheckView])), self::ALL)->assertStatus(200);

        $this->assertSame(['messages', 'agreements', 'identityChecks', 'affiliations', 'accessCards', 'certificationHoldings', 'signatureRequests', 'recurringItems', 'signInSessions', 'personalTokens', 'badgeEnrollments', 'registrations', 'noShows', 'note', 'violations', 'requirements', 'registrationBlocks'], $everything->json('includable'));
        $this->assertSame(['messages', 'agreements', 'identityChecks'], array_keys((array) $everything->json('included')));
        $this->assertSame(['agreements', 'identityChecks'], $members->json('includable'), 'A role of the members area alone gives no messages.');
        $this->assertSame(['agreements', 'identityChecks'], array_keys((array) $members->json('included')));
    }

    public function test_an_admin_whose_powers_are_not_live_is_given_what_a_relationship_gives_and_waits_for_what_only_a_role_gives(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $this->asSomeone(fn (): mixed => $this->app->make(SystemAdmins::class)->grant($guardian));
        $notLive = $this->notLive($guardian);

        $named = $this->read($minor, $notLive, self::ALL)->assertStatus(200);
        $some = $this->read($minor, $notLive, 'agreements')->assertStatus(200);

        $this->assertSame(['agreements'], array_keys((array) $named->json('included')));
        $this->assertSame(['messages', 'agreements', 'identityChecks', 'affiliations', 'accessCards', 'certificationHoldings', 'signatureRequests', 'recurringItems', 'signInSessions', 'personalTokens', 'badgeEnrollments', 'registrations', 'noShows', 'note', 'violations', 'requirements', 'registrationBlocks'], $named->json('includable'));
        $this->assertSame(['messages', 'identityChecks'], $named->json('includeWaiting'), 'Only a role gives them, and its powers are not live.');
        $this->assertSame([], $some->json('includeWaiting'), 'One not named does not wait.');
    }

    public function test_an_admin_is_given_each_list_of_the_person_and_a_role_without_their_permissions_none(): void
    {
        $person = $this->person();
        $named = implode(',', self::LISTS);

        $everything = $this->read($person, $this->signedIn($this->admin()), $named)->assertStatus(200);
        $members = $this->read($person, $this->signedIn($this->staff([Permission::MembersPersonView])), $named)->assertStatus(200);

        $this->assertSame(self::LISTS, array_keys((array) $everything->json('included')));
        foreach (self::LISTS as $list) {
            $this->assertIsArray($everything->json('included.'.$list.'.items'), "{$list} is a page of its list.");
        }
        $this->assertSame([[], [], []], [$members->json('includable'), (array) $members->json('included'), $members->json('includeWaiting')], 'A role that reads the person alone is offered none of them.');
    }

    public function test_the_person_is_given_their_own_lists_but_the_no_shows_and_their_session_is_marked_as_the_one_in_use(): void
    {
        $person = $this->person();

        $response = $this->read($person, $this->signedIn($person), implode(',', self::LISTS))->assertStatus(200);

        $this->assertSame(['recurringItems', 'signInSessions', 'personalTokens', 'badgeEnrollments', 'registrations'], array_keys((array) $response->json('included')), 'An admin alone reads the no-shows.');
        $this->assertSame([true], array_column((array) $response->json('included.signInSessions.items'), 'current'));
    }

    public function test_an_admin_whose_powers_are_not_live_waits_for_the_lists_only_a_role_gives(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $this->asSomeone(fn (): mixed => $this->app->make(SystemAdmins::class)->grant($guardian));

        $response = $this->read($minor, $this->notLive($guardian), implode(',', self::LISTS))->assertStatus(200);

        $this->assertSame(['registrations'], array_keys((array) $response->json('included')), 'A guardian reads their child\'s registrations.');
        $this->assertSame(['recurringItems', 'signInSessions', 'personalTokens', 'badgeEnrollments', 'noShows'], $response->json('includeWaiting'));
    }

    public function test_a_caller_who_holds_the_sign_ins_permission_and_is_not_shown_the_private_class_is_not_given_them(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $this->grantRoleTo($guardian, $this->role([Permission::MembersSignInSessionView, Permission::MembersPersonalTokenView]));
        $as = $this->signedIn($guardian);

        $response = $this->read($minor, $as, 'signInSessions,personalTokens')->assertStatus(200);

        $this->assertSame([['agreements', 'registrations', 'violations'], [], []], [$response->json('includable'), (array) $response->json('included'), $response->json('includeWaiting')], 'Neither is offered, as neither list gives them; what the guardianship gives is.');
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id.'/signInSessions', headers: $as)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id.'/personalTokens', headers: $as)->assertStatus(403);
    }

    public function test_a_key_is_given_each_include_by_its_grant_and_none_waits(): void
    {
        $person = $this->person();
        $key = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersAgreementSignatureView]);

        $response = $this->read($person, $key, self::ALL)->assertStatus(200);

        $this->assertSame(['agreements'], $response->json('includable'));
        $this->assertSame(['agreements'], array_keys((array) $response->json('included')));
        $this->assertSame([], $response->json('includeWaiting'));
    }

    public function test_each_include_is_its_lists_first_page_at_its_size_and_its_cursor_goes_on_in_the_list(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $this->messages($person, 12);
        $this->agreements(2);
        $admin = $this->signedIn($this->admin());

        $read = $this->read($person, $admin, self::ALL)->assertStatus(200);

        foreach (['messages' => 'messages'] as $include => $path) {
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
            'identityChecks' => $this->app->make(PersonIdentityChecksInclude::class),
        ];
        $this->messages($person, 10);
        $this->agreements(10);
        $this->identityChecks($person, 10);
        $few = array_map(fn (object $include): int => $this->statementsOf(fn (): object => $include->resolve($person, $caller)), $includes);
        $this->messages($person, 190);
        $this->agreements(50);
        $this->identityChecks($person, 60);
        $many = array_map(fn (object $include): int => $this->statementsOf(fn (): object => $include->resolve($person, $caller)), $includes);

        $this->assertSame($few, $many, 'Ten records and two hundred cost the same.');
        foreach ($includes as $name => $include) {
            $this->assertLessThanOrEqual($include->statements(), $many[$name], "{$name} runs no more than it states.");
            $this->assertGreaterThan(0, $many[$name], "{$name} was measured.");
        }
    }

    public function test_a_call_with_both_includes_counts_once_against_the_limit(): void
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
     * Some identity checks of a person, recorded as the identity checks part records one, each by a
     * checker of its own.
     *
     * @param  Person  $person  Whose.
     * @param  int  $count  How many.
     */
    private function identityChecks(Person $person, int $count): void
    {
        $checks = $this->app->make(IdentityChecks::class);
        for ($made = 0; $made < $count; $made++) {
            $checker = $this->person();
            $this->asSomeone(fn (): IdentityCheck => $checks->record($person, IdentityDocumentType::Passport, ActedBy::person($checker)));
        }
    }

    /**
     * Some agreements, none of which holds a membership.
     *
     * @param  int  $count  How many.
     */
    private function agreements(int $count): void
    {
        $book = $this->app->make(TestAgreements::class);
        for ($made = 0; $made < $count; $made++) {
            $agreement = $this->asSomeone(fn (): Document => DB::transaction(fn (): Document => $book->create('A sample agreement', 'The text.', [], null)));
            $this->assertInstanceOf(Document::class, $agreement);
        }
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
        $this->app->make(Authorizer::class)->visibleClasses($caller, $person->publicId());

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
        $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $made->key->publicId()));

        return ['Authorization' => 'Bearer '.$token];
    }
}
