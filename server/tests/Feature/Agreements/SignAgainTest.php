<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Agreements\Agreements;
use App\Contracts\People\PersonMerger;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\SignAgainByColumn;
use App\Services\Audit\MigrationWindow;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\PersonAgreementState;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Memberships\MembershipFacts;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * A new version of an agreement that requires everyone to sign again (docs/design.md AGR-3, AGR-8, P6):
 * its publisher sets a day after today, the version keeps it and answers it, and from that day, in the
 * organization's days, a signature of an earlier version no longer counts, whoever gave it and however
 * it was recorded. Signing that version or a later one makes the person current again. Who is current
 * stays derived, in the statements it took before.
 */
final class SignAgainTest extends AgreementsTestCase
{
    public function test_a_day_is_kept_and_answered_on_the_version_the_agreement_and_the_hook_and_none_is_null(): void
    {
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $agreement = $this->agreement();
        $day = $this->dayAhead(7);
        $path = "/api/v1/agreements/{$agreement->key}/versions";

        $published = $this->callOperation('POST', $path, ['text' => 'The second text.', 'signAgainBy' => $day], $as)->assertStatus(201);

        $this->assertAnswersAsDeclared($published);
        $published->assertJsonPath('number', 2)->assertJsonPath('signAgainBy', $day);
        $this->assertSame($day, $this->stored(AgreementVersion::class)->where('agreement_id', $agreement->id)->where('number', 2)->value('sign_again_by'));
        $this->callOperation('GET', "{$path}/2")->assertStatus(200)->assertJsonPath('signAgainBy', $day);
        $this->callOperation('GET', "{$path}/1")->assertStatus(200)->assertJsonPath('signAgainBy', null);
        $listed = collect((array) $this->callOperation('GET', '/api/v1/agreements?limit=200')->assertStatus(200)->json('items'))->firstWhere('key', $agreement->key);
        $this->assertSame(['number' => 2, 'signAgainBy' => $day], ['number' => $listed['currentVersion']['number'], 'signAgainBy' => $listed['currentVersion']['signAgainBy']]);
        $this->assertSame([$day], $this->announcedDays($agreement, 2));

        $this->callOperation('POST', $path, ['text' => 'The third text.'], $as)->assertStatus(201)->assertJsonPath('signAgainBy', null);
        $this->callOperation('POST', $path, ['text' => 'The fourth text.', 'signAgainBy' => null], $as)->assertStatus(201)->assertJsonPath('signAgainBy', null);
        $this->assertSame([null], $this->announcedDays($agreement, 3));
        $this->assertSame([null, null], $this->stored(AgreementVersion::class)->where('agreement_id', $agreement->id)->whereIn('number', [3, 4])->orderBy('number')->pluck('sign_again_by')->all());
    }

    public function test_a_day_of_today_a_day_past_and_a_malformed_day_are_refused_and_making_an_agreement_does_not_take_one(): void
    {
        $this->organizationBehindUtc();
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $agreement = $this->agreement();
        $path = "/api/v1/agreements/{$agreement->key}/versions";

        foreach ([$this->dayAhead(0), $this->dayAhead(-1), '2-1-1', 'tomorrow', $this->dayAhead(1).'T00:00:00'] as $refused) {
            $this->callOperation('POST', $path, ['text' => 'Refused.', 'signAgainBy' => $refused], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['signAgainBy']]]);
        }
        $today = $this->callOperation('POST', $path, ['text' => 'Refused.', 'signAgainBy' => $this->dayAhead(0)], $as)->assertStatus(400);
        $this->assertSame('Choose a day after today, so that people have time to sign.', $today->json('error.fields.signAgainBy'));
        $this->callOperation('POST', '/api/v1/agreements', ['key' => 'again'.bin2hex(random_bytes(3)), 'name' => 'Again', 'text' => 'Again.', 'signAgainBy' => $this->dayAhead(3)], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signAgainBy']]]);
        $this->assertSame(1, $this->currentOf($agreement)->number);

        $this->callOperation('POST', $path, ['text' => 'Tomorrow.', 'signAgainBy' => $this->dayAhead(1)], $as)->assertStatus(201)->assertJsonPath('signAgainBy', $this->dayAhead(1));
    }

    public function test_publishing_with_a_day_is_refused_without_the_permission_to_a_personal_token_and_to_a_key_without_it(): void
    {
        $agreement = $this->agreement();
        [, $viewer] = $this->signedIn([Permission::MembersAgreementView]);
        [, $personal] = $this->signedIn([Permission::MembersAgreementManage], TokenScope::PersonalToken);
        $key = $this->key([Permission::MembersAgreementView]);
        $body = ['text' => 'Refused.', 'signAgainBy' => $this->dayAhead(3)];
        $path = "/api/v1/agreements/{$agreement->key}/versions";

        $this->callOperation('POST', $path, $body, $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $path, $body, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', $path, $body, $key)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(1, $this->currentOf($agreement)->number);
    }

    public function test_a_signer_of_the_earlier_version_is_current_to_the_last_moment_before_the_day_in_the_organizations_zone_and_not_from_its_first(): void
    {
        $this->organizationBehindUtc();
        $this->holdFrom($this->dayAhead(0));
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $day = $this->dayAhead(3);
        $second = $this->book->publish($agreement, 'The second text.', $day);
        ['lastBefore' => $lastBefore, 'first' => $first] = $this->edgeOf($day);
        $this->assertSame($day, $lastBefore->utc()->format('Y-m-d'), 'In the organization\'s zone the day begins hours after the UTC day of its date does.');

        $this->assertTrue($this->signatures->isCurrent($person, $agreement, $lastBefore));
        $this->assertFalse($this->signatures->isCurrent($person, $agreement, $first));
        $this->assertSame([$person->id => true], $this->signatures->currentOfEach([$person], $agreement, $lastBefore));
        $this->assertSame([$person->id => false], $this->signatures->currentOfEach([$person], $agreement, $first));
        $this->assertSame([], $this->toSignOf($person, $agreement, $lastBefore), 'Before the day nothing is still to sign.');
        $this->assertSame([$second->id], $this->toSignOf($person, $agreement, $first), 'From the day the current version is.');
    }

    public function test_from_the_day_a_guardians_signature_and_a_paper_of_the_earlier_version_recorded_after_it_no_longer_count_and_signing_again_counts(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $this->sign($agreement, $minor, $guardian);
        $onPaper = $this->people->person();
        $day = $this->dayAhead(2);
        $this->book->publish($agreement, 'The second text.', $day);
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()));

        $this->travelTo(CarbonImmutable::now()->addDays(2));
        [, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        $this->callOperation('POST', "/api/v1/people/{$onPaper->public_id}/paperSignatures", ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'signedOn' => $day, 'nameAsSigned' => 'Paper Signer'], $as)->assertStatus(201);

        $this->assertFalse($this->signatures->isCurrent($minor, $agreement, $this->now()), 'A guardian\'s signature of the earlier version no longer counts.');
        $this->assertFalse($this->signatures->isCurrent($onPaper, $agreement, $this->now()), 'Nor does one on paper recorded against the earlier version after the day.');

        $this->sign($agreement, $minor, $guardian);
        $this->callOperation('POST', "/api/v1/people/{$onPaper->public_id}/paperSignatures", ['agreementKey' => $agreement->key, 'versionNumber' => 2, 'signedOn' => $day, 'nameAsSigned' => 'Paper Signer'], $as)->assertStatus(201);
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()), 'Signing the new version makes them current again.');
        $this->assertTrue($this->signatures->isCurrent($onPaper, $agreement, $this->now()));
    }

    public function test_a_person_who_signed_the_new_version_and_had_it_voided_is_not_current_from_the_day_and_signs_again(): void
    {
        $agreement = $this->agreement();
        $member = $this->people->withSignIn(42);
        $typist = $this->people->person(42);
        $this->sign($agreement, $member);
        $day = $this->dayAhead(2);
        $this->book->publish($agreement, 'The second text.', $day);
        $this->signAt($agreement, $typist, AgreementSigningPlace::Registering);
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($member, $typist, $member));

        $this->travelTo(CarbonImmutable::now()->addDays(2));
        $this->assertFalse($this->signatures->isCurrent($member, $agreement, $this->now()), 'A voided signature of the new version does not stand in for it.');
        $this->assertSame($day, $this->stateOf($member, $agreement)->signAgainBy, 'The voided signature is left out of the highest version signed.');

        $this->sign($agreement, $member);
        $this->assertTrue($this->signatures->isCurrent($member, $agreement, $this->now()));
        $this->assertNull($this->stateOf($member, $agreement)->signAgainBy);
    }

    public function test_a_later_version_with_no_day_lifts_no_earlier_day_and_two_days_each_count_from_their_own_day(): void
    {
        $agreement = $this->agreement();
        $first = $this->people->person();
        $this->sign($agreement, $first);
        $secondDay = $this->dayAhead(3);
        $this->book->publish($agreement, 'The second text.', $secondDay);
        $second = $this->people->person();
        $this->sign($agreement, $second);
        $this->book->publish($agreement, 'The third text.');
        $third = $this->people->person();
        $this->sign($agreement, $third);
        $fourthDay = $this->dayAhead(6);
        $this->book->publish($agreement, 'The fourth text.', $fourthDay);
        $people = [$first, $second, $third];

        $this->assertSame([$first->id => true, $second->id => true, $third->id => true], $this->signatures->currentOfEach($people, $agreement, $this->edgeOf($secondDay)['lastBefore']));
        $this->assertSame([$first->id => false, $second->id => true, $third->id => true], $this->signatures->currentOfEach($people, $agreement, $this->edgeOf($secondDay)['first']), 'The third version, with no day, lifts nothing of the second\'s.');
        $this->assertSame([$first->id => false, $second->id => true, $third->id => true], $this->signatures->currentOfEach($people, $agreement, $this->edgeOf($fourthDay)['lastBefore']));
        $this->assertSame([$first->id => false, $second->id => false, $third->id => false], $this->signatures->currentOfEach($people, $agreement, $this->edgeOf($fourthDay)['first']));
        foreach ($people as $person) {
            $this->assertSame($this->signatures->currentOfEach([$person], $agreement, $this->edgeOf($fourthDay)['first'])[$person->id], $this->signatures->isCurrent($person, $agreement, $this->edgeOf($fourthDay)['first']));
        }

        $this->travelTo($this->edgeOf($fourthDay)['first']);
        $this->sign($agreement, $first);
        $this->assertTrue($this->signatures->isCurrent($first, $agreement, $this->now()), 'Signing the newest version makes them current again.');
    }

    public function test_a_signature_that_runs_out_and_a_day_end_it_at_whichever_comes_first(): void
    {
        $shortLived = $this->agreement(lifetimeDays: 5);
        $longLived = $this->agreement(lifetimeDays: 30);
        $person = $this->people->person();
        $this->sign($shortLived, $person);
        $this->sign($longLived, $person);
        $this->book->publish($shortLived, 'The second text.', $this->dayAhead(20));
        $this->book->publish($longLived, 'The second text.', $this->dayAhead(10));

        $this->travelTo(CarbonImmutable::now()->addDays(6));
        $this->assertFalse($this->signatures->isCurrent($person, $shortLived, $this->now()), 'It ran out before the day.');
        $this->assertTrue($this->signatures->isCurrent($person, $longLived, $this->now()));
        $this->travelTo($this->edgeOf($this->dayAhead(4))['first']);
        $this->assertFalse($this->signatures->isCurrent($person, $longLived, $this->now()), 'The day came before it ran out.');
    }

    public function test_many_people_are_judged_in_the_statements_one_was_and_as_each_is_judged_alone(): void
    {
        $agreement = $this->agreement();
        $people = [];
        for ($index = 0; $index < 4; $index++) {
            $people[] = $this->people->person();
        }
        $this->sign($agreement, $people[0]);
        $this->sign($agreement, $people[1]);
        $day = $this->dayAhead(2);
        $this->book->publish($agreement, 'The second text.', $day);
        $this->sign($agreement, $people[1]);
        $this->sign($agreement, $people[2]);
        $at = $this->edgeOf($day)['first'];

        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements += str_contains($query->sql, '"agreement_') ? 1 : 0;
        });
        $judged = $this->signatures->currentOfEach($people, $agreement, $at);

        $this->assertSame(2, $statements, 'The versions with their days, and the signatures of them all.');
        $this->assertSame([$people[0]->id => false, $people[1]->id => true, $people[2]->id => true, $people[3]->id => false], $judged);
        foreach ($people as $person) {
            $this->assertSame($judged[$person->id], $this->signatures->isCurrent($person, $agreement, $at));
        }
    }

    public function test_the_list_and_the_include_say_whether_the_person_is_current_and_by_when_they_sign_again_to_whom_may_see_it(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $nothing = $this->people->person();
        $earlier = $this->people->person();
        $newer = $this->people->person();
        $this->sign($agreement, $earlier);
        $this->sign($agreement, $minor, $guardian);
        $secondDay = $this->dayAhead(4);
        $this->book->publish($agreement, 'The second text.', $secondDay);
        $this->sign($agreement, $newer);
        $thirdDay = $this->dayAhead(8);
        $this->book->publish($agreement, 'The third text.', $thirdDay);
        [, $admin] = $this->signedIn([Permission::MembersAgreementView, Permission::MembersPersonView]);

        $this->assertSame(['current' => false, 'signAgainBy' => null], $this->listed($nothing, $agreement, $admin));
        $this->assertSame(['current' => true, 'signAgainBy' => $secondDay], $this->listed($earlier, $agreement, $admin), 'Of two days ahead, the earlier.');
        $this->assertSame(['current' => true, 'signAgainBy' => $thirdDay], $this->listed($newer, $agreement, $admin));
        [, $asGuardian] = $this->signedIn(person: $guardian);
        $this->assertSame(['current' => true, 'signAgainBy' => $secondDay], $this->listed($minor, $agreement, $asGuardian), 'The guardian is given the child\'s.');
        [, $stranger] = $this->signedIn();
        $this->callOperation('GET', "/api/v1/people/{$earlier->public_id}/agreements", headers: $stranger)->assertStatus(404);

        $this->travelTo($this->edgeOf($secondDay)['first']);
        [, $admin] = $this->signedIn([Permission::MembersAgreementView, Permission::MembersPersonView]);
        $this->assertSame(['current' => false, 'signAgainBy' => $secondDay], $this->listed($earlier, $agreement, $admin), 'The day is given after it has come.');
        $this->assertSame(['current' => true, 'signAgainBy' => $thirdDay], $this->listed($newer, $agreement, $admin));
        $this->sign($agreement, $earlier);
        $this->assertSame(['current' => true, 'signAgainBy' => null], $this->listed($earlier, $agreement, $admin), 'Signing the newest leaves no day.');

        $self = $this->people->withSignIn();
        $this->sign($agreement, $self);
        [, $asSelf] = $this->signedIn(person: $self);
        $this->assertSame(['current' => true, 'signAgainBy' => null], $this->listed($self, $agreement, $asSelf), 'The person themselves is given theirs.');
    }

    public function test_the_migration_keeps_no_day_on_a_version_there_already_is_and_while_it_is_pending_a_day_is_refused_and_who_is_current_is_as_it_was(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        [, $viewer] = $this->signedIn([Permission::MembersAgreementView]);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE agreement_versions DROP COLUMN sign_again_by');
            });
            $this->guardedAgain();

            $refused = $this->callOperation('POST', "/api/v1/agreements/{$agreement->key}/versions", ['text' => 'Refused while pending.', 'signAgainBy' => $this->dayAhead(2)], $as)->assertStatus(400);
            $this->assertSame('You can\'t require everyone to sign again until the update finishes.', $refused->json('error.fields.signAgainBy'), 'A day is refused, not dropped, since a version is never changed.');
            $this->assertSame(1, $this->currentOf($agreement)->number);
            $published = $this->callOperation('POST', "/api/v1/agreements/{$agreement->key}/versions", ['text' => 'Published while pending.'], $as)->assertStatus(201);
            $published->assertJsonPath('number', 2)->assertJsonPath('signAgainBy', null);
            $this->callOperation('GET', '/api/v1/agreements?limit=200')->assertStatus(200);
            $this->callOperation('GET', "/api/v1/agreements/{$agreement->key}/versions/2")->assertStatus(200)->assertJsonPath('signAgainBy', null);
            $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?limit=200", headers: $viewer)->assertStatus(200);
            $this->travelTo(CarbonImmutable::now()->addDays(3));
            $this->assertTrue($this->signatures->isCurrent($person, $agreement, $this->now()), 'While the column is pending nobody is asked to sign again.');
            $this->assertSame([$person->id => true], $this->signatures->currentOfEach([$person], $agreement, $this->now()));

            $migration = require base_path('database/migrations/2026_11_18_470101_let_a_version_of_an_agreement_require_signing_again.php');
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration): void {
                $migration->up();
            });
            $this->guardedAgain();

            $this->assertSame([null, null], $this->stored(AgreementVersion::class)->where('agreement_id', $agreement->id)->orderBy('number')->pluck('sign_again_by')->all(), 'Every version there is keeps none.');
            $this->assertTrue($this->signatures->isCurrent($person, $agreement, $this->now()), 'A person current before the migration is current after it.');
        } finally {
            DB::rollBack();
            $this->guardedAgain();
        }
    }

    /**
     * A day some days from today, in the organization's days.
     *
     * @param  int  $days  How many days on; negative for a day past.
     */
    private function dayAhead(int $days): string
    {
        return MembershipFacts::addDays($this->app->make(MembershipDays::class)->today(), $days);
    }

    /**
     * The last moment before a day and its first moment, in the organization's time zone.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return array{lastBefore: CarbonImmutable, first: CarbonImmutable}
     */
    private function edgeOf(string $day): array
    {
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $day, $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        $this->assertInstanceOf(CarbonImmutable::class, $first);

        return ['lastBefore' => $first->subMicrosecond(), 'first' => $first];
    }

    /**
     * The days announced for a version as it was published.
     *
     * @param  Agreement  $agreement  The agreement.
     * @param  int  $number  The version's number.
     * @return list<?string>
     */
    private function announcedDays(Agreement $agreement, int $number): array
    {
        /** @var list<?string> */
        return DB::table('hook_outbox')->where('name', 'agreement.versionPublished')->whereRaw("facts->>'agreementKey' = ?", [$agreement->key])->whereRaw("(facts->>'versionNumber')::int = ?", [$number])
            ->pluck(DB::raw("facts->>'signAgainBy' as day"))->all();
    }

    /**
     * The row keys of the versions of one agreement a person still has to sign at a moment.
     *
     * @param  Person  $person  The person.
     * @param  Agreement  $agreement  The agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int>
     */
    private function toSignOf(Person $person, Agreement $agreement, \DateTimeImmutable $at): array
    {
        $ofIt = array_filter($this->signatures->stillToSign($person, $at), static fn (AgreementVersion $version): bool => $version->agreement_id === $agreement->id);

        return array_values(array_map(static fn (AgreementVersion $version): int => $version->id, $ofIt));
    }

    /**
     * Where a person stands in one agreement now.
     *
     * @param  Person  $person  The person.
     * @param  Agreement  $agreement  The agreement.
     */
    private function stateOf(Person $person, Agreement $agreement): PersonAgreementState
    {
        return $this->signatures->statesOf($person, [$agreement], $this->now())[0];
    }

    /**
     * Whether a person is current in one agreement and by when they sign again, as their list and the
     * include of their read give it alike.
     *
     * @param  Person  $person  The person.
     * @param  Agreement  $agreement  The agreement.
     * @param  array<string, string>  $as  Who asks.
     * @return array{current: mixed, signAgainBy: mixed}
     */
    private function listed(Person $person, Agreement $agreement, array $as): array
    {
        $list = $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?limit=200", headers: $as)->assertStatus(200);
        $this->assertSame('no-store', $list->headers->get('Cache-Control'));
        $theirs = collect((array) $list->json('items'))->firstWhere('agreementKey', $agreement->key);
        $this->assertIsArray($theirs);
        $included = collect((array) $this->callOperation('GET', "/api/v1/people/{$person->public_id}?include=agreements", headers: $as)->assertStatus(200)->json('included.agreements.items'))->firstWhere('agreementKey', $agreement->key);
        $this->assertIsArray($included);
        $this->assertSame([$theirs['current'], $theirs['signAgainBy']], [$included['current'], $included['signAgainBy']], 'The include answers what the list does.');

        return ['current' => $theirs['current'], 'signAgainBy' => $theirs['signAgainBy']];
    }

    /**
     * Record a signature of an agreement's current version, given at a place.
     *
     * @param  Agreement  $agreement  The agreement.
     * @param  Person  $person  Whom it is for.
     * @param  AgreementSigningPlace  $place  Where it was given.
     */
    private function signAt(Agreement $agreement, Person $person, AgreementSigningPlace $place): void
    {
        $signed = DB::transaction(fn (): object => $this->signatures->record(new SignatureToRecord($this->currentOf($agreement), $person, 'Typed Name', $place)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::ReportsPersonalDataExport, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.bin2hex(random_bytes(4)),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * Ask the database again whether the column is there, as a server just started would, and make the
     * agreements' services again with that answer.
     */
    private function guardedAgain(): void
    {
        $this->app->instance(SignAgainByColumn::class, new SignAgainByColumn(DB::connection()));
        foreach ([AgreementBook::class, AgreementSignatures::class, Agreements::class] as $holdsIt) {
            $this->app->forgetInstance($holdsIt);
        }
        $this->book = $this->app->make(AgreementBook::class);
        $this->signatures = $this->app->make(AgreementSignatures::class);
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
