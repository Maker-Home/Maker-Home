<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\People\PersonMerger;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Permission;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\PersonAgreementState;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Memberships\MembershipDetails;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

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
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->agreement();
        $day = $this->dayAhead(7);
        $path = "/api/v1/documents/{$agreement->public_id}/versions";

        $published = $this->publishText($agreement, 'The second text.', $as, ['signAgainBy' => $day])->assertStatus(201);

        $this->assertRespondsAsDeclared($published);
        $published->assertJsonPath('version', 2);
        $this->assertSame($day, $this->stored(DocumentVersion::class)->where('document_id', $agreement->id)->where('number', 2)->value('sign_again_by'));
        $this->callOperation('GET', "{$path}/2")->assertStatus(200)->assertJsonPath('signAgainBy', $day);
        $this->callOperation('GET', "{$path}/1")->assertStatus(200)->assertJsonPath('signAgainBy', null);
        $listed = collect((array) $this->callOperation('GET', '/api/v1/documents?signing=true&limit=200')->assertStatus(200)->json('items'))->firstWhere('id', $agreement->public_id);
        $this->assertSame(2, $listed['version']);
        $this->assertSame([$day], $this->announcedDays($agreement, 2));

        $this->publishText($agreement, 'The third text.', $as)->assertStatus(201);
        $this->publishText($agreement, 'The fourth text.', $as, ['signAgainBy' => null])->assertStatus(201);
        $this->assertSame([null], $this->announcedDays($agreement, 3));
        $this->assertSame([null, null], $this->stored(DocumentVersion::class)->where('document_id', $agreement->id)->whereIn('number', [3, 4])->orderBy('number')->pluck('sign_again_by')->all());
    }

    public function test_a_day_of_today_a_day_past_and_a_malformed_day_are_refused_and_making_an_agreement_does_not_take_one(): void
    {
        $this->organizationBehindUtc();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $agreement = $this->agreement();

        foreach ([$this->dayAhead(0), $this->dayAhead(-1), '2-1-1', 'tomorrow', $this->dayAhead(1).'T00:00:00'] as $refused) {
            $this->publishText($agreement, 'Refused.', $as, ['signAgainBy' => $refused])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['signAgainBy']]]);
        }
        $today = $this->publishText($agreement, 'Refused.', $as, ['signAgainBy' => $this->dayAhead(0)])->assertStatus(400);
        $this->assertSame('Choose a day after today, so that people have time to sign.', $today->json('error.fields.signAgainBy'));
        $this->callOperation('POST', '/api/v1/documents', ['title' => 'Again', 'body' => 'Again.', 'signAgainBy' => $this->dayAhead(3)], [...$as, 'Idempotency-Key' => 'document-'.bin2hex(random_bytes(8))])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signAgainBy']]]);
        $this->assertSame(1, $this->currentOf($agreement)->number);

        $this->publishText($agreement, 'Tomorrow.', $as, ['signAgainBy' => $this->dayAhead(1)])->assertStatus(201);
        $this->assertSame($this->dayAhead(1), $this->currentOf($agreement)->sign_again_by);
    }

    public function test_publishing_with_a_day_is_refused_without_the_permission_to_a_personal_token_and_to_a_key_without_it(): void
    {
        $agreement = $this->agreement();
        [, $viewer] = $this->signedIn([Permission::MembersAgreementSignatureView]);
        $key = $this->key([Permission::MembersAgreementSignatureView]);
        $more = ['signAgainBy' => $this->dayAhead(3)];

        $this->publishText($agreement, 'Refused.', $viewer, $more)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->publishText($agreement, 'Refused.', $key, $more)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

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
        $second = $this->repository->publish($agreement, 'The second text.', $day);
        ['lastBefore' => $lastBefore, 'first' => $first] = $this->edgeOf($day);
        $this->assertSame($day, $lastBefore->utc()->format('Y-m-d'), 'In the organization\'s zone the day begins hours after the UTC day of its date does.');

        $this->assertTrue($this->signatures->isCurrent($person, $agreement, $lastBefore));
        $this->assertFalse($this->signatures->isCurrent($person, $agreement, $first));
        $this->assertSame([$person->id => true], $this->signatures->isCurrentByPerson([$person], $agreement, $lastBefore));
        $this->assertSame([$person->id => false], $this->signatures->isCurrentByPerson([$person], $agreement, $first));
        $this->assertSame([], $this->toSignOf($person, $agreement, $lastBefore), 'Before the day nothing is still to sign.');
        $this->assertSame([$second->id], $this->toSignOf($person, $agreement, $first), 'From the day the current version is.');
    }

    public function test_from_the_day_a_guardians_signature_and_a_paper_of_the_earlier_version_recorded_after_it_no_longer_count_and_signing_again_counts(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $this->sign($agreement, $minor, $guardian);
        $this->sign($agreement, $minor);
        $onPaper = $this->people->person();
        $day = $this->dayAhead(2);
        $this->repository->publish($agreement, 'The second text.', $day);
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()));

        $this->travelTo(CarbonImmutable::now()->addDays(2));
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersPersonView]);
        $this->callOperation('POST', "/api/v1/people/{$onPaper->public_id}/paperSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $day, 'nameAsSigned' => 'Paper Signer'], $as)->assertStatus(201);

        $this->assertFalse($this->signatures->isCurrent($minor, $agreement, $this->now()), 'The guardian\'s and the child\'s signatures of the earlier version no longer count.');
        $this->assertFalse($this->signatures->isCurrent($onPaper, $agreement, $this->now()), 'Nor does one on paper recorded against the earlier version after the day.');

        $this->sign($agreement, $minor, $guardian);
        $this->sign($agreement, $minor);
        $this->callOperation('POST', "/api/v1/people/{$onPaper->public_id}/paperSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 2, 'signedOn' => $day, 'nameAsSigned' => 'Paper Signer'], $as)->assertStatus(201);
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
        $this->repository->publish($agreement, 'The second text.', $day);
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
        $this->repository->publish($agreement, 'The second text.', $secondDay);
        $second = $this->people->person();
        $this->sign($agreement, $second);
        $this->repository->publish($agreement, 'The third text.');
        $third = $this->people->person();
        $this->sign($agreement, $third);
        $fourthDay = $this->dayAhead(6);
        $this->repository->publish($agreement, 'The fourth text.', $fourthDay);
        $people = [$first, $second, $third];

        $this->assertSame([$first->id => true, $second->id => true, $third->id => true], $this->signatures->isCurrentByPerson($people, $agreement, $this->edgeOf($secondDay)['lastBefore']));
        $this->assertSame([$first->id => false, $second->id => true, $third->id => true], $this->signatures->isCurrentByPerson($people, $agreement, $this->edgeOf($secondDay)['first']), 'The third version, with no day, lifts nothing of the second\'s.');
        $this->assertSame([$first->id => false, $second->id => true, $third->id => true], $this->signatures->isCurrentByPerson($people, $agreement, $this->edgeOf($fourthDay)['lastBefore']));
        $this->assertSame([$first->id => false, $second->id => false, $third->id => false], $this->signatures->isCurrentByPerson($people, $agreement, $this->edgeOf($fourthDay)['first']));
        foreach ($people as $person) {
            $this->assertSame($this->signatures->isCurrentByPerson([$person], $agreement, $this->edgeOf($fourthDay)['first'])[$person->id], $this->signatures->isCurrent($person, $agreement, $this->edgeOf($fourthDay)['first']));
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
        $this->repository->publish($shortLived, 'The second text.', $this->dayAhead(20));
        $this->repository->publish($longLived, 'The second text.', $this->dayAhead(10));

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
        $this->repository->publish($agreement, 'The second text.', $day);
        $this->sign($agreement, $people[1]);
        $this->sign($agreement, $people[2]);
        $at = $this->edgeOf($day)['first'];

        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements += str_contains($query->sql, '"agreement_') || str_contains($query->sql, '"document_versions"') ? 1 : 0;
        });
        $this->signatures->isCurrentByPerson([$people[0]], $agreement, $at);
        $one = $statements;
        $judged = $this->signatures->isCurrentByPerson($people, $agreement, $at);

        $this->assertSame($one, $statements - $one, 'Four people cost the statements one does.');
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
        $this->sign($agreement, $minor);
        $secondDay = $this->dayAhead(4);
        $this->repository->publish($agreement, 'The second text.', $secondDay);
        $this->sign($agreement, $newer);
        $thirdDay = $this->dayAhead(8);
        $this->repository->publish($agreement, 'The third text.', $thirdDay);
        [, $admin] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);

        $this->assertSame(['current' => false, 'signAgainBy' => null], ApiTestCase::withoutTags($this->listed($nothing, $agreement, $admin)));
        $this->assertSame(['current' => true, 'signAgainBy' => $secondDay], ApiTestCase::withoutTags($this->listed($earlier, $agreement, $admin)), 'Of two days ahead, the earlier.');
        $this->assertSame(['current' => true, 'signAgainBy' => $thirdDay], ApiTestCase::withoutTags($this->listed($newer, $agreement, $admin)));
        [, $asGuardian] = $this->signedIn(person: $guardian);
        $this->assertSame(['current' => true, 'signAgainBy' => $secondDay], ApiTestCase::withoutTags($this->listed($minor, $agreement, $asGuardian)), 'The guardian is given the child\'s.');
        [, $stranger] = $this->signedIn();
        $this->callOperation('GET', "/api/v1/people/{$earlier->public_id}/agreements", headers: $stranger)->assertStatus(403);

        $this->travelTo($this->edgeOf($secondDay)['first']);
        [, $admin] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);
        $this->assertSame(['current' => false, 'signAgainBy' => $secondDay], ApiTestCase::withoutTags($this->listed($earlier, $agreement, $admin)), 'The day is given after it has come.');
        $this->assertSame(['current' => true, 'signAgainBy' => $thirdDay], ApiTestCase::withoutTags($this->listed($newer, $agreement, $admin)));
        $this->sign($agreement, $earlier);
        $this->assertSame(['current' => true, 'signAgainBy' => null], ApiTestCase::withoutTags($this->listed($earlier, $agreement, $admin)), 'Signing the newest leaves no day.');

        $self = $this->people->withSignIn();
        $this->sign($agreement, $self);
        [, $asSelf] = $this->signedIn(person: $self);
        $this->assertSame(['current' => true, 'signAgainBy' => null], ApiTestCase::withoutTags($this->listed($self, $agreement, $asSelf)), 'The person themselves is given theirs.');
    }

    /**
     * A day some days from today, in the organization's days.
     *
     * @param  int  $days  How many days on; negative for a day past.
     */
    private function dayAhead(int $days): string
    {
        return MembershipDetails::addDays($this->app->make(MembershipDays::class)->today(), $days);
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
     * @param  Document  $agreement  The agreement.
     * @param  int  $number  The version's number.
     * @return list<?string>
     */
    private function announcedDays(Document $agreement, int $number): array
    {
        /** @var list<?string> */
        return DB::table('hook_outbox')->where('name', 'agreement.versionPublished')->whereRaw("ids->>'documentId' = ?", [$agreement->public_id])->whereRaw("(details->>'versionNumber')::int = ?", [$number])
            ->pluck(DB::raw("details->>'signAgainBy' as day"))->all();
    }

    /**
     * The row keys of the versions of one agreement a person still has to sign at a moment.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int>
     */
    private function toSignOf(Person $person, Document $agreement, \DateTimeImmutable $at): array
    {
        $ofIt = array_filter($this->signatures->listUnsigned($person, $at), static fn (DocumentVersion $version): bool => $version->document_id === $agreement->id);

        return array_values(array_map(static fn (DocumentVersion $version): int => $version->id, $ofIt));
    }

    /**
     * Where a person stands in one agreement now.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     */
    private function stateOf(Person $person, Document $agreement): PersonAgreementState
    {
        return $this->signatures->statesOf($person, [$agreement], $this->now())[0];
    }

    /**
     * Whether a person is current in one agreement and by when they sign again, as their list and the
     * include of their read give it alike.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  array<string, string>  $as  Who asks.
     * @return array{current: mixed, signAgainBy: mixed}
     */
    private function listed(Person $person, Document $agreement, array $as): array
    {
        // The run's other tests leave agreements asked of everyone, so the person's list is followed page by
        // page, and the include, the list's first page, is held to that page whole.
        $base = "/api/v1/people/{$person->public_id}/agreements";
        $first = $this->callOperation('GET', $base, headers: $as)->assertStatus(200);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $included = (array) $this->callOperation('GET', "/api/v1/people/{$person->public_id}?include=agreements", headers: $as)->assertStatus(200)->json('included.agreements.items');
        $facts = static fn (array $items): array => array_map(static fn (mixed $item): array => [((array) $item)['documentId'] ?? null, ((array) $item)['current'] ?? null, ((array) $item)['signAgainBy'] ?? null], $items);
        $this->assertSame($facts((array) $first->json('items')), $facts($included), 'The include answers what the list does.');
        $theirs = null;
        $page = $first;
        while (true) {
            $theirs = collect((array) $page->json('items'))->firstWhere('documentId', $agreement->public_id);
            $cursor = $page->json('nextCursor');
            if ($theirs !== null || ! is_string($cursor)) {
                break;
            }
            $page = $this->callOperation('GET', $base.'?cursor='.$cursor, headers: $as)->assertStatus(200);
        }
        $this->assertIsArray($theirs);

        return ['current' => $theirs['current'], 'signAgainBy' => $theirs['signAgainBy']];
    }

    /**
     * Record a signature of an agreement's current version, given at a place.
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Whom it is for.
     * @param  AgreementSigningPlace  $place  Where it was given.
     */
    private function signAt(Document $agreement, Person $person, AgreementSigningPlace $place): void
    {
        $signed = DB::transaction(fn (): object => $this->signatures->recordSignature(new RecordSignatureRequest($this->currentOf($agreement), $person, 'Typed Name', $place)));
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
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.bin2hex(random_bytes(4)),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
