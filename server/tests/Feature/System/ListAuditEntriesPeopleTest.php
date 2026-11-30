<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\ActorContext;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\Memberships\MembershipWriter;
use App\Http\Requests\Audit\ListAuditEntriesRequest;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\People\Guardianship;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Audit\AuditReader;
use App\Services\Memberships\MembershipService;
use App\Services\People\HouseholdService;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use App\Support\People\DetailsChange;
use App\Support\Refusal;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\People\PeopleOperationsTestCase;
use Tests\Support\Api\RecordingKeyVerifier;
use Tests\Support\FakeActorContext;
use Tests\Support\Permissions\FixedKeyPermissions;

/**
 * The operation listAuditEntries over real people and the real permission function (docs/design.md
 * AUD-2, AUD-7, PRM-15, R73): everything about a person, their contact points changed by someone else
 * and their membership's periods and corrections included, under their id and the ids merged into theirs; a kept-apart value read by whoever may see it
 * on that person, as their own, as a guardian, as a payer, by a role or by a key; and a reading by a
 * role's or a key's grant recorded as a sensitive read on the person, where a relationship's is not.
 */
final class ListAuditEntriesPeopleTest extends PeopleOperationsTestCase
{
    public function test_a_guardian_reads_their_childs_profile_values_and_no_reading_is_recorded(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(12));
        $this->give($guardian, $this->auditReader());
        $this->changedBySomeoneElse($minor, '+15550100'.random_int(10, 99));

        $values = $this->valuesAbout($minor, $this->signedIn($guardian));

        $this->assertSame($minor->display_name, $values['person']['displayName']);
        $this->assertNull($values['person']['dateOfBirth'], 'A guardian does not see the age class.');
        $this->assertStringStartsWith('+1555', (string) $values['contactPoint']['value'], 'A phone number, changed by someone else, is the child\'s and is read by who sees their profile.');
        $this->assertSame(0, $this->readingsOf($minor));
    }

    public function test_a_person_reads_their_own_values_and_no_reading_is_recorded(): void
    {
        $person = $this->person(30);
        $this->give($person, $this->auditReader());

        $values = $this->valuesAbout($person, $this->signedIn($person));

        $this->assertSame($person->display_name, $values['person']['displayName']);
        $this->assertSame($person->date_of_birth, $values['person']['dateOfBirth']);
        $this->assertNotNull($values['contactPoint']['value']);
        $this->assertSame(0, $this->readingsOf($person));
    }

    public function test_a_payer_reads_what_the_household_lets_them_and_no_reading_is_recorded(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $this->give($payer, $this->auditReader());

        $values = $this->valuesAbout($adult, $this->signedIn($payer));

        $this->assertNull($values['person']['displayName'], 'An earlier display name is read as the legal name is, which a payer does not see of another adult.');
        $this->assertNull($values['person']['dateOfBirth']);
        $this->assertNull($values['contactPoint']['value'] ?? null, 'A payer does not see another adult\'s profile.');
        $this->assertSame(0, $this->readingsOf($adult));
    }

    public function test_a_payer_who_also_holds_a_staff_role_and_reads_more_than_the_household_shows_is_recorded(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $this->give($payer, $this->auditReader());
        $this->give($payer, $this->role(self::everyPermissionOf([Area::Members])));

        $values = $this->valuesAbout($adult, $this->signedIn($payer));

        $this->assertSame($adult->date_of_birth, $values['person']['dateOfBirth'], 'The role shows the age class, which no relationship of a payer does.');
        $this->assertSame(1, $this->readingsOf($adult), 'What the role let through is another person\'s record opened, though the payer sees their name by the household.');
    }

    public function test_a_role_reads_another_persons_values_and_each_reading_is_recorded_on_them(): void
    {
        $reader = $this->staff(self::everyPermissionOf([Area::Members]));
        $this->give($reader, $this->auditReader());
        $other = $this->person(41);
        $as = $this->signedIn($reader);

        $values = $this->valuesAbout($other, $as);
        $this->valuesAbout($other, $as);

        $this->assertSame($other->date_of_birth, $values['person']['dateOfBirth']);
        $this->assertSame(2, $this->readingsOf($other), 'One sensitive read for each page that showed the values.');
        $reading = DB::table('audit_entries')->where('record_type', 'person')->where('record_public_id', $other->public_id)
            ->where('type', 'sensitiveRead')->orderByDesc('sequence')->first();
        $this->assertNotNull($reading);
        $this->assertSame(['listAuditEntries', $reader->public_id, '[]'], [$reading->operation_id, $reading->actor_person_id, $reading->changes]);
        $this->assertSame(0, $this->readingsOf($reader), 'Nobody is recorded whose values the page did not show.');
    }

    public function test_a_key_reads_the_values_its_permissions_give_and_its_reading_is_recorded(): void
    {
        $other = $this->person(52);
        [$withAge, $without] = $this->keysHolding(
            [Permission::SystemAuditEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersDateOfBirthView],
            [Permission::SystemAuditEntryView],
        );

        $seen = $this->valuesAbout($other, $withAge);
        $this->assertSame(1, $this->readingsOf($other));
        $unseen = $this->valuesAbout($other, $without);

        $this->assertSame($other->date_of_birth, $seen['person']['dateOfBirth']);
        $this->assertSame($other->display_name, $seen['person']['displayName']);
        $this->assertNull($unseen['person']['dateOfBirth']);
        $this->assertNull($unseen['person']['displayName']);
        $this->assertSame(1, $this->readingsOf($other), 'A key that saw nothing of the person read nothing of theirs.');
    }

    public function test_what_another_person_did_to_a_persons_membership_is_in_their_history(): void
    {
        $memberships = $this->app->make(MembershipFixture::class);
        $holder = $this->person(35);
        $membership = $this->asSomeone(fn (): Membership => $memberships->inGoodStanding(null, $holder));
        $period = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->firstOrFail();
        $this->assertInstanceOf(MembershipPeriod::class, $period);
        $service = $this->app->make(MembershipService::class);
        $someoneElse = FakeActorContext::person($this->ids->next()->value);
        $correction = $this->app->make(ActorContext::class)->actingAs($someoneElse, fn (): MembershipPeriodCorrection|Refusal => $service->correctPeriod($period, $memberships->day(15), MembershipWriter::Payment));
        $renewal = $this->app->make(ActorContext::class)->actingAs($someoneElse, fn (): MembershipPeriod|Refusal => $service->recordPeriod($membership, $memberships->day(16), $memberships->day(45), MembershipWriter::Payment));
        $this->assertInstanceOf(MembershipPeriodCorrection::class, $correction);
        $this->assertInstanceOf(MembershipPeriod::class, $renewal);
        $reader = $this->staff(self::everyPermissionOf([Area::Members]));
        $this->give($reader, $this->auditReader());

        $response = $this->callOperation('GET', '/api/v1/auditEntries?limit=200&aboutPersonId='.$holder->public_id, headers: $this->signedIn($reader))->assertStatus(200);

        /** @var list<array{record: array{type: string, id: string}}> $items */
        $items = (array) $response->json('items');
        $records = array_map(static fn (array $entry): string => $entry['record']['type'].' '.$entry['record']['id'], $items);
        $this->assertContains($membership->auditRecordType().' '.$membership->public_id, $records);
        $this->assertContains($period->auditRecordType().' '.$period->public_id, $records, 'A paid period names the membership, not the person.');
        $this->assertContains($correction->auditRecordType().' '.$correction->public_id, $records, 'A correction names the period, made by someone else.');
        $this->assertContains($renewal->auditRecordType().' '.$renewal->public_id, $records, 'A paid period recorded by someone else names the membership.');
    }

    public function test_a_households_membership_a_paid_period_and_a_change_of_payer_are_in_the_history_of_a_member_who_does_not_hold_it(): void
    {
        $memberships = $this->app->make(MembershipFixture::class);
        ['membership' => $membership, 'household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $memberships->family());
        $someoneElse = FakeActorContext::person($this->ids->next()->value);
        $renewal = $this->app->make(ActorContext::class)->actingAs($someoneElse, fn (): MembershipPeriod|Refusal => $this->app->make(MembershipService::class)->recordPeriod($membership, $memberships->day(21), $memberships->day(50), MembershipWriter::Payment));
        $this->assertInstanceOf(MembershipPeriod::class, $renewal);
        $changed = $this->app->make(ActorContext::class)->actingAs($someoneElse, fn (): true|Refusal => DB::transaction(fn (): true|Refusal => $this->app->make(HouseholdService::class)->changePayer($household, $adult)));
        $this->assertTrue($changed);
        $reader = $this->staff(self::everyPermissionOf([Area::Members]));
        $this->give($reader, $this->auditReader());

        $adultsHistory = $this->recordsAbout($adult, $reader);
        $payersHistory = $this->recordsAbout($payer, $reader);

        $this->assertNotSame($adult->id, $membership->person_id, 'The adult is a member of the household and does not hold its membership.');
        $this->assertContains($membership->auditRecordType().' '.$membership->public_id, $adultsHistory, 'The household\'s membership is in the history of each of its members.');
        $this->assertContains($renewal->auditRecordType().' '.$renewal->public_id, $adultsHistory, 'So is a paid period of it.');
        $this->assertContains($household->auditRecordType().' '.$household->public_id, $adultsHistory, 'So is the household, with its change of payer.');
        $this->assertContains($household->auditRecordType().' '.$household->public_id, $payersHistory, 'The household is the history of the payer it had.');
    }

    public function test_past_the_ceiling_of_records_followed_the_answer_says_the_history_is_cut_short_and_by_how_many_records(): void
    {
        $memberships = $this->app->make(MembershipFixture::class);
        $holder = $this->person(36);
        $membership = $this->asSomeone(fn (): Membership => $memberships->inGoodStanding(null, $holder));
        $period = (new MembershipPeriod)->newQuery()->where('membership_id', $membership->id)->firstOrFail();
        $this->assertInstanceOf(MembershipPeriod::class, $period);
        $reader = $this->staff(self::everyPermissionOf([Area::Members]));
        $this->give($reader, $this->auditReader());
        $as = $this->signedIn($reader);

        // Past a ceiling of one, the membership the person's id names is followed no further, to its period.
        $this->app->when(AuditReader::class)->needs('$recordCeiling')->give(static fn (): int => 1);
        $cut = $this->callOperation('GET', '/api/v1/auditEntries?limit=200&type=change&aboutPersonId='.$holder->public_id, headers: $as)->assertStatus(200);

        $records = array_map(static fn (array $entry): string => $entry['record']['type'].' '.$entry['record']['id'], (array) $cut->json('items'));
        $this->assertContains($membership->auditRecordType().' '.$membership->public_id, $records);
        $this->assertNotContains($period->auditRecordType().' '.$period->public_id, $records);
        $this->assertGreaterThan(0, $cut->json('recordsNotFollowed'), 'The answer says the history was cut short.');
        $this->assertNull($cut->json('nextCursor'), 'Its last page reads as the last, so only the field says what is missing.');
    }

    public function test_a_persons_history_walked_two_at_a_time_says_a_total_of_exactly_the_entries_walked_an_entry_they_made_on_themselves_once(): void
    {
        $holder = $this->person(36);
        $this->changedBySomeoneElse($holder, '+15550121'.random_int(10, 99));
        // What the person changes on their own record is done to them and done by them: two branches of the history reach it.
        foreach (['Own Name One', 'Own Name Two'] as $name) {
            $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person($holder->public_id), fn (): Person|Refusal => $this->app->make(PersonRecords::class)->changeDetails($holder, new DetailsChange(displayName: $name)));
        }
        $reader = $this->staff(self::everyPermissionOf([Area::Members]));
        $this->give($reader, $this->auditReader());
        $as = $this->signedIn($reader);

        $seen = [];
        $totals = [];
        $cursor = null;
        $pages = 0;
        do {
            $response = $this->callOperation('GET', '/api/v1/auditEntries?limit=2&type=change&returnTotalSize=true&aboutPersonId='.$holder->public_id.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $response->json('items') as $entry) {
                $seen[] = is_array($entry) ? $entry['id'] : null;
            }
            $totals[] = [$response->json('totalSize'), $response->json('totalSizeIsMore')];
            $cursor = $response->json('nextCursor');
            $pages++;
        } while (is_string($cursor) && $pages < 100);

        $this->assertSame(array_values(array_unique($seen)), $seen, 'Each entry comes once.');
        $this->assertGreaterThan(2, count($seen));
        $this->assertSame(array_fill(0, $pages, [count($seen), false]), $totals, 'Every page says a total of exactly the entries walked, an entry two branches reach counted once.');
    }

    public function test_a_persons_history_paged_two_at_a_time_across_types_of_record_holds_every_entry_once_newest_first(): void
    {
        $memberships = $this->app->make(MembershipFixture::class);
        $holder = $this->person(36);
        $membership = $this->asSomeone(fn (): Membership => $memberships->inGoodStanding(null, $holder));
        $this->changedBySomeoneElse($holder, '+15550111'.random_int(10, 99));
        $reader = $this->staff(self::everyPermissionOf([Area::Members]));
        $this->give($reader, $this->auditReader());
        $as = $this->signedIn($reader);
        // Changes alone: each read records a reading on the person, which would be the next page's newest entry.
        $whole = $this->callOperation('GET', '/api/v1/auditEntries?limit=200&type=change&aboutPersonId='.$holder->public_id, headers: $as)->assertStatus(200);
        /** @var list<array{id: string, at: string, record: array{type: string}}> $all */
        $all = (array) $whole->json('items');

        $paged = [];
        $cursor = null;
        $pages = 0;
        do {
            $response = $this->callOperation('GET', '/api/v1/auditEntries?limit=2&type=change&aboutPersonId='.$holder->public_id.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            /** @var list<array{id: string}> $items */
            $items = (array) $response->json('items');
            array_push($paged, ...array_map(static fn (array $entry): string => $entry['id'], $items));
            $cursor = $response->json('nextCursor');
            $pages++;
        } while (is_string($cursor) && $pages < 100);

        $types = array_values(array_unique(array_map(static fn (array $entry): string => $entry['record']['type'], $all)));
        $this->assertGreaterThanOrEqual(3, count($types), 'The history holds entries of the person, their contact point and their membership and its period.');
        $this->assertContains($membership->auditRecordType(), $types);
        $this->assertSame(array_map(static fn (array $entry): string => $entry['id'], $all), $paged, 'Paged two at a time, every entry comes once, in the same order as one page.');
        $this->assertSame((int) ceil(count($all) / 2), $pages);
        $times = array_map(static fn (array $entry): string => $entry['at'], $all);
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times, 'Newest first.');
    }

    public function test_a_guardianship_is_in_the_history_of_the_guardian_as_well_as_the_child(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(9));
        $guardianship = $this->stored(Guardianship::class)->where('guardian_person_id', $guardian->id)->where('person_id', $minor->id)->firstOrFail();
        $this->assertInstanceOf(Guardianship::class, $guardianship);
        $reader = $this->staff(self::everyPermissionOf([Area::Members]));
        $this->give($reader, $this->auditReader());

        $this->assertContains($guardianship->auditRecordType().' '.$guardianship->public_id, $this->recordsAbout($guardian, $reader));
        $this->assertContains($guardianship->auditRecordType().' '.$guardianship->public_id, $this->recordsAbout($minor, $reader));
    }

    public function test_a_merged_records_entries_are_the_kept_persons_and_are_read_as_theirs(): void
    {
        $kept = $this->person(33);
        $merged = $this->person(33);
        $done = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $this->assertInstanceOf(Person::class, $done);
        $reader = $this->staff(self::everyPermissionOf([Area::Members]));
        $this->give($reader, $this->auditReader());

        $response = $this->callOperation('GET', '/api/v1/auditEntries?limit=200&aboutPersonId='.$kept->public_id, headers: $this->signedIn($reader))->assertStatus(200);

        $datesOfBirth = [];
        /** @var list<array{record: array{type: string, id: ?string, name: ?string}, changes: list<array{field: string, after: mixed}>}> $items */
        $items = (array) $response->json('items');
        foreach ($items as $entry) {
            foreach (self::withoutTags($entry['record']) === ['type' => 'person', 'id' => $merged->public_id, 'name' => null] ? $entry['changes'] : [] as $change) {
                if ($change['field'] === 'dateOfBirth') {
                    $datesOfBirth[] = $change['after'];
                }
            }
        }
        $this->assertContains($merged->date_of_birth, $datesOfBirth, 'The merged record\'s own history is the kept person\'s, and its values are read as theirs.');
        $this->assertSame(1, $this->readingsOf($kept), 'The merged record\'s values are read on the person kept.');
        $this->assertSame(0, DB::table('audit_entries')->where('record_public_id', $merged->public_id)->where('type', 'sensitiveRead')->count());
    }

    /**
     * Forget the audit list's form request after each call too.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListAuditEntriesRequest::class);

        return $response;
    }

    /**
     * The records of every entry about a person, as type and id, read by a reader of the trail.
     *
     * @param  Person  $about  The person.
     * @param  Person  $reader  Who reads.
     * @return list<string>
     */
    private function recordsAbout(Person $about, Person $reader): array
    {
        $response = $this->callOperation('GET', '/api/v1/auditEntries?limit=200&aboutPersonId='.$about->public_id, headers: $this->signedIn($reader))->assertStatus(200);
        /** @var list<array{record: array{type: string, id: string}}> $items */
        $items = (array) $response->json('items');

        return array_values(array_unique(array_map(static fn (array $entry): string => $entry['record']['type'].' '.$entry['record']['id'], $items)));
    }

    /**
     * A role that reads the trail and sees nobody's fields by itself.
     */
    private function auditReader(): Role
    {
        return $this->role([Permission::SystemAuditEntryView]);
    }

    /**
     * Give a person a phone number, as another person acting.
     *
     * @param  Person  $person  The person.
     * @param  string  $phone  The number.
     */
    private function changedBySomeoneElse(Person $person, string $phone): void
    {
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person($this->ids->next()->value), fn (): Person|Refusal => $this->app->make(PersonRecords::class)->changeDetails(
            $person,
            new DetailsChange(changesPhone: true, phone: $phone),
        ));
    }

    /**
     * The newest value after of each field of each type of record, in everything about a person, as a
     * caller reads it: null where it is not shown.
     *
     * @param  Person  $about  The person.
     * @param  array<string, string>  $as  The caller's header.
     * @return array<string, array<string, mixed>>
     */
    private function valuesAbout(Person $about, array $as): array
    {
        $response = $this->callOperation('GET', '/api/v1/auditEntries?limit=200&type=change&aboutPersonId='.$about->public_id, headers: $as)->assertStatus(200);
        $values = [];
        /** @var list<array{record: array{type: string}, changes: list<array{field: string, after: mixed}>}> $items */
        $items = (array) $response->json('items');
        foreach ($items as $entry) {
            foreach ($entry['changes'] as $change) {
                if (! array_key_exists($change['field'], $values[$entry['record']['type']] ?? [])) {
                    $values[$entry['record']['type']][$change['field']] = $change['after'];
                }
            }
        }

        return $values;
    }

    /**
     * How many readings of a person's values through the audit list are recorded on them.
     *
     * @param  Person  $person  The person.
     */
    private function readingsOf(Person $person): int
    {
        return DB::table('audit_entries')->where('record_type', 'person')->where('record_public_id', $person->public_id)
            ->where('type', 'sensitiveRead')->where('operation_id', 'listAuditEntries')->count();
    }

    /**
     * The headers of integration keys calling alone, each given exactly some permissions.
     *
     * @param  list<Permission>  ...$held  What each key holds.
     * @return list<array<string, string>>
     */
    private function keysHolding(array ...$held): array
    {
        $given = [];
        $headers = [];
        foreach ($held as $permissions) {
            $keyId = $this->ids->next();
            $given[$keyId->value] = $permissions;
            $token = $this->ids->next()->value;
            $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
            $headers[] = ['Authorization' => 'Bearer '.$token];
        }
        $this->app->instance(KeyPermissions::class, new FixedKeyPermissions($given));
        $this->app->instance(IntegrationKeyVerifier::class, new RecordingKeyVerifier);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->app->forgetInstance(PermissionAnswer::class);

        return $headers;
    }
}
