<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\Memberships\Plan;
use App\Models\Notifications\TextConsent;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Services\Notifications\TextConsentBook;
use App\Services\People\ProfileFields;
use App\Support\People\DetailsChange;
use App\Support\People\NewProfileField;
use App\Support\People\ProfileFieldValueToSet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Ledger\LedgerTestCase;
use Tests\Support\FakeActorContext;

/**
 * The fields of a person's record that its own read gives whole (docs/design.md R581, R585, PRM-15,
 * SEC-10, D187, D246): their values of the organization's fields, whether they may be texted, their
 * household, their memberships not ended, the roles they hold now and their balance. Each caller sees only
 * the classes their relationship or their permission shows, exactly as the reads these fields replace
 * showed them; the balance is worked out only for a caller who sees the person's money; and a row of the
 * list of people carries none of the fields read alone, at no cost to the page.
 */
final class PersonWholeFieldsTest extends LedgerTestCase
{
    /** The fields of a person's answer that its own read alone gives. */
    private const array READ_ALONE = ['nameFields', 'profileFields', 'adminFields', 'household', 'memberships', 'roles', 'balance'];

    public function test_a_person_reads_their_own_record_whole_with_the_memberships_not_ended_newest_first(): void
    {
        ['membership' => $family, 'adult' => $adult] = $this->fixture->family();
        $ended = $this->fixture->inGoodStanding(holder: $adult);
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(function () use ($ended): bool {
            $ended->ends_on = $this->fixture->day(-2);
            $ended->save();

            return true;
        }));
        $own = $this->fixture->inGoodStanding(holder: $adult);
        $this->values($adult, ['name' => 'they', 'profile' => 'Welding', 'admin' => 'An admin note']);
        $this->ledgerRows->invoice($adult, [1500]);
        [, $as] = $this->signedIn([Permission::EventsEventView], person: $adult);

        $read = $this->read($adult, $as)->assertStatus(200);

        $this->assertSame([$own->public_id, $family->public_id], array_column((array) $read->json('memberships'), 'id'), 'The memberships that cover them and have not ended, newest first.');
        $this->assertSame(3, count((array) $this->callOperation('GET', '/api/v1/people/'.$adult->public_id.'/memberships', headers: $as)->assertStatus(200)->json('items')), 'Every one they ever held is still their list.');
        $read->assertJsonPath('household.payer.id', $this->payerOfFamily($family->household_id))->assertJsonPath('household.id', $read->json('householdId'));
        $read->assertJsonPath('nameFields.0.value', 'they')->assertJsonPath('profileFields.0.value', 'Welding')->assertJsonMissingPath('adminFields');
        $read->assertJsonPath('balance.owed.amount', 1500)->assertJsonPath('balance.overdue.currency', self::CURRENCY);
        $read->assertJsonCount(1, 'roles')->assertJsonPath('mayBeTexted', false);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
    }

    public function test_a_person_whose_memberships_have_all_ended_reads_none_in_force_and_their_standing_ended_and_one_never_covered_reads_none(): void
    {
        $person = $this->people->withSignIn();
        $ended = $this->fixture->inGoodStanding(holder: $person);
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(function () use ($ended): bool {
            $ended->ends_on = $this->fixture->day(-2);
            $ended->save();

            return true;
        }));
        [, $as] = $this->signedIn(person: $person);
        $never = $this->people->withSignIn();
        [, $asNever] = $this->signedIn(person: $never);

        $this->read($person, $as)->assertStatus(200)->assertJsonPath('memberships', [])->assertJsonPath('standing', 'ended')->assertJsonPath('plan.id', $this->stored(Plan::class)->whereKey($ended->plan_id)->value('public_id'));
        $this->read($never, $asNever)->assertStatus(200)->assertJsonPath('memberships', [])->assertJsonPath('standing', null)->assertJsonPath('plan', null);
    }

    public function test_each_relationship_sees_the_whole_fields_its_classes_show_and_nothing_more(): void
    {
        ['membership' => $family, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->family();
        $outside = $this->people->person(44);
        $this->assertTrue($this->app->make(Guardianships::class)->add($outside, $minor));
        foreach ([$payer, $adult, $minor] as $person) {
            $this->values($person, ['name' => 'Name of '.$person->public_id, 'profile' => 'Profile of '.$person->public_id]);
            $this->ledgerRows->invoice($person, [700]);
        }
        $this->give($adult, [Permission::EventsEventView]);
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $asGuardian] = $this->signedIn(person: $outside);
        [, $asStranger] = $this->signedIn();

        // The payer and another adult on the account see the entire account, and never the roles or the contact details.
        foreach ([[$asPayer, $adult], [$asAdult, $payer]] as [$as, $subject]) {
            $read = $this->read($subject, $as)->assertStatus(200);
            $this->assertSame(['nameFields', 'household', 'memberships', 'balance'], $this->wholeFieldsOf($read));
            $read->assertJsonPath('memberships.0.id', $family->public_id)->assertJsonPath('nameFields.0.value', 'Name of '.$subject->public_id);
            $this->assertIsInt($read->json('balance.owed.amount'));
        }
        // The payer is also the young person's guardian: the account, and the profile a guardian sees.
        $this->assertSame(['nameFields', 'profileFields', 'household', 'memberships', 'balance'], $this->wholeFieldsOf($this->read($minor, $asPayer)->assertStatus(200)));
        // A guardian outside the account sees the child's profile and none of the account.
        $guardianRead = $this->read($minor, $asGuardian)->assertStatus(200);
        $this->assertSame(['nameFields', 'profileFields'], $this->wholeFieldsOf($guardianRead));
        $guardianRead->assertJsonPath('profileFields.0.value', 'Profile of '.$minor->public_id)->assertJsonPath('mayBeTexted', false);
        // A young person on the account reads their own record whole, and nobody else's.
        $this->assertSame(self::wholeOf(['nameFields', 'profileFields', 'household', 'memberships', 'roles', 'balance']), $this->wholeFieldsOf($this->read($minor, $asMinor)->assertStatus(200)));
        // A child reads who their guardian is, and not the guardian's record; nor does someone with no relationship, as an instructor has none to a record.
        foreach ([[$asMinor, $payer], [$asMinor, $outside], [$asStranger, $adult], [$asGuardian, $payer]] as [$as, $subject]) {
            $this->assertSame($this->unknown($as)->getContent(), $this->read($subject, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->getContent());
        }
    }

    public function test_an_admin_whose_role_reads_people_sees_their_fields_and_account_and_neither_their_roles_nor_their_money(): void
    {
        $person = $this->people->person();
        $this->values($person, ['name' => 'they', 'profile' => 'Welding', 'admin' => 'Prefers mornings']);
        $this->fixture->inGoodStanding(holder: $person);
        $this->ledgerRows->invoice($person, [900]);
        $this->give($person, [Permission::EventsEventView]);
        [, $lookUp] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView]);
        [, $everything] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::SystemRoleView, Permission::MoneyAccountView]);

        $read = $this->read($person, $lookUp)->assertStatus(200);
        $this->assertSame(['nameFields', 'profileFields', 'adminFields', 'household', 'memberships'], $this->wholeFieldsOf($read), 'A role that sees people and their memberships sees the household and the memberships.');
        $read->assertJsonPath('adminFields.0.value', 'Prefers mornings');

        $whole = $this->read($person, $everything)->assertStatus(200);
        $this->assertSame(self::READ_ALONE, $this->wholeFieldsOf($whole));
        $whole->assertJsonPath('household', null)->assertJsonCount(1, 'memberships')->assertJsonCount(1, 'roles')->assertJsonPath('balance.owed.amount', 900);
    }

    public function test_a_personal_token_reads_its_own_persons_roles_and_money_and_nobody_elses_record(): void
    {
        $person = $this->people->withSignIn();
        $this->give($person, [Permission::EventsEventView]);
        $this->ledgerRows->invoice($person, [400]);
        [, $token] = $this->signedInWithPersonalToken(person: $person);

        $read = $this->read($person, $token)->assertStatus(200);

        $read->assertJsonCount(1, 'roles')->assertJsonPath('balance.owed.amount', 400)->assertJsonPath('household', null)->assertJsonPath('memberships', []);
        $this->assertSame($this->unknown($token)->getContent(), $this->read($this->people->person(), $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->getContent());
    }

    public function test_a_personal_token_its_person_narrowed_reads_their_money_and_roles_only_with_those_areas_and_one_of_everything_reads_them_whole(): void
    {
        $person = $this->people->withSignIn();
        $this->give($person, [Permission::EventsEventView]);
        $this->ledgerRows->invoice($person, [400]);
        [, $browser] = $this->signedIn(person: $person);
        $members = $this->callers->withPersonalToken($person, [TokenScope::MembersRead])['headers'];
        $more = $this->callers->withPersonalToken($person, [TokenScope::MembersRead, TokenScope::MoneyRead, TokenScope::SystemRead])['headers'];
        $whole = $this->callers->withPersonalToken($person)['headers'];

        $narrow = $this->read($person, $members)->assertStatus(200);
        $this->assertArrayNotHasKey('balance', (array) $narrow->json());
        $this->assertArrayNotHasKey('roles', (array) $narrow->json());
        $narrow->assertJsonPath('id', $person->public_id);
        $this->read($person, $more)->assertStatus(200)->assertJsonCount(1, 'roles')->assertJsonPath('balance.owed.amount', 400);
        $this->assertSame($this->read($person, $browser)->assertStatus(200)->json(), $this->read($person, $whole)->assertStatus(200)->json(), 'A token of everything reads what its person reads.');
    }

    public function test_a_key_that_reads_people_sees_what_its_permissions_show_and_the_money_only_with_the_permission_to_see_an_account(): void
    {
        $person = $this->people->person();
        $this->values($person, ['profile' => 'Welding']);
        $this->ledgerRows->invoice($person, [1100]);
        $reads = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $invoices = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyInvoiceView]);
        $accounts = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);

        $this->assertSame(['nameFields', 'profileFields', 'adminFields'], $this->wholeFieldsOf($this->read($person, $reads)->assertStatus(200)));
        $this->assertNotContains('balance', $this->wholeFieldsOf($this->read($person, $invoices)->assertStatus(200)), 'The balance is of the class of a person\'s money, which the permission to see invoices does not show.');
        $this->read($person, $accounts)->assertStatus(200)->assertJsonPath('balance.owed.amount', 1100);
    }

    public function test_the_balance_is_worked_out_only_for_a_caller_who_sees_the_persons_money(): void
    {
        $person = $this->people->person();
        $this->ledgerRows->invoice($person, [600]);
        [, $lookUp] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $money] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);

        $this->assertSame(0, $this->statementsOn(['invoice'], fn (): TestResponse => $this->read($person, $lookUp)->assertStatus(200)), 'Nothing of the ledger is read for a caller who may not see it.');
        $this->assertGreaterThan(0, $this->statementsOn(['invoice'], fn (): TestResponse => $this->read($person, $money)->assertStatus(200)->assertJsonPath('balance.owed.amount', 600)));
    }

    public function test_a_person_may_be_texted_only_while_their_consent_stands_at_their_own_confirmed_number(): void
    {
        $person = $this->people->person();
        $number = '+1 555 201 '.sprintf('%04d', random_int(0, 9999));
        $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(changesPhone: true, phone: $number));
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($person): bool {
            $point = (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('type', 'phone')->where('for_messages', true)->firstOrFail();
            $point->confirmed_at = CarbonImmutable::now()->utc();
            $point->save();

            return true;
        }));
        [, $lookUp] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->read($person, $lookUp)->assertStatus(200)->assertJsonPath('mayBeTexted', false);

        $book = $this->app->make(TextConsentBook::class);
        $consent = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $book->give($person, $number, $book->wordingVersion(), NotificationTextConsentPlace::Portal)));
        $this->assertInstanceOf(TextConsent::class, $consent);

        $this->read($person, $lookUp)->assertStatus(200)->assertJsonPath('mayBeTexted', true);
        $this->assertSame([true], array_column((array) $this->callOperation('GET', '/api/v1/people?search='.urlencode($person->display_name), headers: $lookUp)->assertStatus(200)->json('items'), 'mayBeTexted'), 'A row carries it too.');
    }

    public function test_a_row_of_the_list_of_people_carries_no_field_read_alone_and_reads_nothing_for_them(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::SystemRoleView, Permission::MoneyAccountView]);
        $few = 'Few'.bin2hex(random_bytes(4));
        $many = 'Many'.bin2hex(random_bytes(4));
        foreach ([$few => 2, $many => 6] as $tag => $count) {
            for ($n = 0; $n < $count; $n++) {
                $person = $this->people->person(name: "{$tag} Member {$n}");
                $this->fixture->inGoodStanding(holder: $person);
                $this->values($person, ['name' => 'they']);
                $this->give($person, [Permission::EventsEventView]);
                $this->ledgerRows->invoice($person, [300]);
            }
        }
        $fewWhole = $this->statementsOn(['profile_field_values'], fn (): TestResponse => $this->callOperation('GET', '/api/v1/people?search='.$few, headers: $as)->assertStatus(200));
        $rows = (array) $this->callOperation('GET', '/api/v1/people?search='.$few, headers: $as)->assertStatus(200)->json('items');
        $fewRoles = $this->statementsOn(['role_grants', 'invoice'], fn (): TestResponse => $this->callOperation('GET', '/api/v1/people?search='.$few, headers: $as)->assertStatus(200));
        $manyRoles = $this->statementsOn(['role_grants', 'invoice'], fn (): TestResponse => $this->callOperation('GET', '/api/v1/people?search='.$many, headers: $as)->assertStatus(200));
        $fewConsents = $this->statementsOn(['text_consents'], fn (): TestResponse => $this->callOperation('GET', '/api/v1/people?search='.$few, headers: $as)->assertStatus(200));
        $manyConsents = $this->statementsOn(['text_consents'], fn (): TestResponse => $this->callOperation('GET', '/api/v1/people?search='.$many, headers: $as)->assertStatus(200));

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $this->assertSame([], array_values(array_intersect(array_keys($row), self::READ_ALONE)), 'A row leaves out every field read alone.');
            $this->assertSame('good', $row['standing']);
            $this->assertFalse($row['mayBeTexted']);
        }
        $this->assertSame(0, $fewWhole, 'A page reads none of the values of the organization\'s fields.');
        $this->assertSame($fewRoles, $manyRoles, 'Nor anyone\'s roles or balance, however many it holds.');
        $this->assertSame(1, $fewConsents, 'Whether each may be texted is read for the whole page at once.');
        $this->assertSame($fewConsents, $manyConsents);
    }

    public function test_the_three_reads_folded_into_the_record_are_gone(): void
    {
        $person = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemRoleView, Permission::MoneyInvoiceView, Permission::MoneyAccountView]);

        foreach (['balance', 'profileFields', 'givenRoles'] as $tail) {
            $this->assertContains($this->call('GET', '/api/v1/people/'.$person->public_id.'/'.$tail, [], [], [], $this->transformHeadersToServerVars($as))->getStatusCode(), [404, 405], $tail);
        }
    }

    /**
     * Read a person's record.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  Who reads it.
     * @return TestResponse<Response>
     */
    private function read(Person $person, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $headers);
    }

    /**
     * Read a person nobody has, as a caller who holds no permission to read every person.
     *
     * @param  array<string, string>  $headers  Who reads it.
     * @return TestResponse<Response>
     */
    private function unknown(array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value, headers: $headers)->assertStatus(403);
    }

    /**
     * The fields read alone that an answer carries, in the answer's order.
     *
     * @param  TestResponse<Response>  $read  The answer.
     * @return list<string>
     */
    private function wholeFieldsOf(TestResponse $read): array
    {
        return array_values(array_intersect(array_keys((array) $read->json()), self::READ_ALONE));
    }

    /**
     * The fields read alone among some names, in the answer's order.
     *
     * @param  list<string>  $names  The names.
     * @return list<string>
     */
    private static function wholeOf(array $names): array
    {
        return array_values(array_intersect(self::READ_ALONE, $names));
    }

    /**
     * Give a person a value of a new field of each class named.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $values  The value, by the field's visibility (`name`, `profile`, `admin`).
     */
    private function values(Person $person, array $values): void
    {
        $fields = $this->app->make(ProfileFields::class);
        foreach ($values as $visibility => $value) {
            $type = ProfileFieldVisibility::from($visibility);
            $field = $fields->create(new NewProfileField('field'.bin2hex(random_bytes(5)), 'A sample field', $type, false));
            $this->assertInstanceOf(ProfileField::class, $field);
            $this->assertTrue($fields->set($person, [new ProfileFieldValueToSet($field->key, $value)], [$type->visibilityClass()]));
        }
    }

    /**
     * The public id of the person who pays for a household.
     *
     * @param  ?int  $householdKey  The household's row key.
     */
    private function payerOfFamily(?int $householdKey): string
    {
        $payer = DB::table('households')->where('id', $householdKey)->value('payer_person_id');

        return (string) DB::table('people')->where('id', $payer)->value('public_id');
    }

    /**
     * How many statements a call ran that name any of some tables.
     *
     * @param  list<string>  $tables  The start of each table's name.
     * @param  \Closure(): TestResponse<Response>  $call  The call.
     */
    private function statementsOn(array $tables, \Closure $call): int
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
        $call();
        $counted = $count;

        return $counted;
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }
}
