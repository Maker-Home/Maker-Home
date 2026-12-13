<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\Documents\Document;
use App\Models\Permissions\RoleGrant;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Documents\DocumentRepository;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Documents\DocumentChange;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;

/**
 * What the agreement reports give, one test for each behavior (docs/design.md AGR-9, AGR-3, AGR-8, REP-2,
 * REP-4): who is current and who is not, a person under 18 with one part, a past day and the day to sign
 * again by; the signatures of a period, a voided one marked, and the signer filter; whose signature runs
 * out within the days chosen and on which day, by its lifetime or a day to sign again by; where no
 * agreement is named, a row for each person and each agreement the areas at the top list, none where none
 * is listed, and nothing found for an id that names none; a signature at a check-in tablet with the
 * credential shown and who pointed it; the old keys answered as no report; and what a run of who is
 * current costs.
 */
final class AgreementReportsTest extends AgreementReportsTestCase
{
    /** How many people the test of a run's cost adds to the three it starts with. */
    private const int MORE_PEOPLE = 27;

    public function test_the_status_tells_who_is_current_the_part_still_to_sign_and_the_day_to_sign_again_by_and_a_past_day_reads_what_was_signed_by_then(): void
    {
        $agreement = $this->agreement();
        $this->travel(-5)->days();
        $late = $this->people->person(name: 'Late Example');
        $this->travelBack();
        $current = $this->people->person(name: 'Current Example');
        $unsigned = $this->people->person(name: 'Unsigned Example');
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->signed($agreement, $current);
        $this->signed($agreement, $late);
        $this->signed($agreement, $minor, $guardian);
        $this->app->make(TestAgreements::class)->publish($agreement, 'The second text.', $this->day(10));
        $viewer = $this->viewer();
        $people = [$current, $unsigned, $minor, $late];

        $rows = $this->rowsOf($this->runReport('agreementStatus', ['parameters' => ['documentId' => $agreement->public_id]], $viewer), $people);
        $byPerson = array_column($rows, null, 'personId');
        $this->assertSame([true, null, $this->day(10), 'none'], [$byPerson[$current->public_id]['current'], $byPerson[$current->public_id]['stillToSign'], $byPerson[$current->public_id]['signAgainBy'], $byPerson[$current->public_id]['status']]);
        $this->assertSame([false, 'person', null], [$byPerson[$unsigned->public_id]['current'], $byPerson[$unsigned->public_id]['stillToSign'], $byPerson[$unsigned->public_id]['signAgainBy']]);
        $this->assertSame([false, 'person'], [$byPerson[$minor->public_id]['current'], $byPerson[$minor->public_id]['stillToSign']], 'A person under 18 with the guardian\'s part alone still signs their own.');
        $this->assertSame(['Current Example', 'Late Example', 'Unsigned Example'], array_values(array_filter(array_column($rows, 'person'), static fn (string $name): bool => str_ends_with($name, ' Example'))), 'By name.');

        $past = $this->rowsOf($this->runReport('agreementStatus', ['on' => $this->day(-1), 'parameters' => ['documentId' => $agreement->public_id]], $viewer), $people);
        $this->assertSame([[$late->public_id, false, 'person']], array_map(static fn (array $row): array => [$row['personId'], $row['current'], $row['stillToSign']], $past), 'A past day holds those on file by then, judged by what they had signed by then.');

        $notCurrent = $this->rowsOf($this->runReport('agreementStatus', ['parameters' => ['documentId' => $agreement->public_id, 'current' => 'false']], $viewer), $people);
        $this->assertSame(self::idsOf([$unsigned, $minor]), self::sorted(array_column($notCurrent, 'personId')));
    }

    public function test_the_signatures_of_a_period_are_given_newest_first_a_voided_one_marked_and_kept_to_one_signer(): void
    {
        $agreement = $this->agreement();
        $early = $this->people->person(name: 'Early Example');
        $recent = $this->people->person(name: 'Recent Example');
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->signed($agreement, $early, at: $this->daysAgo(10));
        $voided = $this->signed($agreement, $recent, at: $this->daysAgo(4));
        DB::transaction(static fn (): bool => (new AgreementSignatureVoid(['agreement_signature_id' => $voided->id, 'reason' => AgreementSignatureVoidReason::MergedRecord]))->save());
        $this->signed($agreement, $recent, at: $this->daysAgo(2));
        $this->signed($agreement, $minor, $guardian);
        $viewer = $this->viewer();
        $people = [$early, $recent, $minor];
        $last = ['documentId' => $agreement->public_id];

        $rows = $this->rowsOf($this->runReport('agreementSignatures', ['from' => $this->day(-5), 'to' => $this->day(), 'parameters' => $last], $viewer), $people);
        $this->assertSame([[$minor->public_id, 'guardian', false], [$recent->public_id, 'person', false], [$recent->public_id, 'person', true]], array_map(static fn (array $row): array => [$row['personId'], $row['signer'], $row['voided']], $rows), 'Newest first, the voided one listed and marked.');
        $this->assertSame([1, 'portal', 'Signed '.$minor->display_name], [$rows[0]['version'], $rows[0]['place'], $rows[0]['nameAsSigned']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/', (string) $rows[0]['signedAt']);

        $before = $this->rowsOf($this->runReport('agreementSignatures', ['from' => $this->day(-12), 'to' => $this->day(-6), 'parameters' => $last], $viewer), $people);
        $this->assertSame([$early->public_id], array_column($before, 'personId'), 'The period\'s bounds hold.');

        $byGuardian = $this->rowsOf($this->runReport('agreementSignatures', ['from' => $this->day(-12), 'to' => $this->day(), 'parameters' => [...$last, 'signer' => 'guardian']], $viewer), $people);
        $this->assertSame([$minor->public_id], array_column($byGuardian, 'personId'));
    }

    public function test_a_signature_at_a_check_in_tablet_gives_the_credential_shown_and_who_pointed_it_and_its_person_sees_the_credential_alone(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $instructor = $this->people->person();
        $this->signed($agreement, $person);
        $version = $this->app->make(TestAgreements::class)->currentVersions([$agreement])[$agreement->id];
        $atTablet = DB::transaction(fn (): AgreementSignature|Refusal => $this->app->make(AgreementSignatures::class)->recordSignature(new RecordSignatureRequest($version, $person, 'Tablet Signer', AgreementSigningPlace::CheckInTablet, credentialType: AccessCredentialType::Badge, pointedByPersonKey: $instructor->id)));
        $this->assertInstanceOf(AgreementSignature::class, $atTablet);
        [, $asOwn] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView], person: $person);
        $body = ['from' => $this->day(), 'to' => $this->day(), 'parameters' => ['documentId' => $agreement->public_id]];

        $rows = $this->rowsOf($this->runReport('agreementSignatures', $body, $this->viewer()), [$person]);
        $this->assertSame([['checkInTablet', 'badge', $instructor->display_name], ['portal', null, null]], self::byPlace($rows), 'Blank where no credential was shown and no tablet pointed.');
        $own = $this->rowsOf($this->runReport('agreementSignatures', $body, $asOwn), [$person]);
        $this->assertSame([['checkInTablet', 'badge', null], ['portal', null, null]], self::byPlace($own), 'Who pointed the tablet is what admins record.');
    }

    public function test_the_people_whose_signature_runs_out_within_the_days_chosen_are_given_with_the_day_by_its_lifetime_or_a_day_to_sign_again_by(): void
    {
        $lasting = $this->agreement(40);
        $runningOut = $this->people->person(name: 'Running Example');
        $fresh = $this->people->person(name: 'Fresh Example');
        $unsigned = $this->people->person(name: 'Unsigned Example');
        $this->signed($lasting, $runningOut, at: $this->daysAgo(30));
        $this->signed($lasting, $fresh, at: $this->daysAgo(1));
        $viewer = $this->viewer();
        $people = [$runningOut, $fresh, $unsigned];

        $rows = $this->rowsOf($this->runReport('agreementSignaturesExpiring', ['parameters' => ['documentId' => $lasting->public_id]], $viewer), $people);
        $this->assertSame([[$runningOut->public_id, $this->day(10), 'none']], array_map(static fn (array $row): array => [$row['personId'], $row['expiresOn'], $row['status']], $rows), 'Its lifetime ends inside the window; one signed yesterday runs out after it, and one who never signed is not current now.');
        $this->assertSame([], $this->rowsOf($this->runReport('agreementSignaturesExpiring', ['parameters' => ['documentId' => $lasting->public_id, 'withinDays' => '7']], $viewer), $people), 'Nobody stops within seven days.');

        $again = $this->agreement();
        $this->signed($again, $fresh);
        $this->app->make(TestAgreements::class)->publish($again, 'The second text.', $this->day(5));
        $this->assertSame([[$fresh->public_id, $this->day(5)]], array_map(static fn (array $row): array => [$row['personId'], $row['expiresOn']], $this->rowsOf($this->runReport('agreementSignaturesExpiring', ['parameters' => ['documentId' => $again->public_id, 'withinDays' => '7']], $viewer), $people)), 'A day to sign again by ends it on that day.');
    }

    public function test_a_person_the_agreement_is_not_asked_of_has_no_row_of_status_or_expiry_and_their_signature_is_listed(): void
    {
        $agreement = $this->agreement(40);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Stewards '.bin2hex(random_bytes(4)), []));
        $holder = $this->people->person(name: 'Holder Example');
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($holder, $role, null, ActedBy::system()));
        $outside = $this->people->person(name: 'Outside Example');
        $this->signed($agreement, $holder, at: $this->daysAgo(30));
        $this->signed($agreement, $outside, at: $this->daysAgo(30));
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($agreement, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)), null));
        $viewer = $this->viewer();
        $people = [$holder, $outside];
        $named = ['documentId' => $agreement->public_id];

        $this->assertSame([$holder->public_id], array_column($this->rowsOf($this->runReport('agreementStatus', ['parameters' => $named], $viewer), $people), 'personId'), 'The status: a row only for whom it is asked of.');
        $this->assertSame([$holder->public_id], array_column($this->rowsOf($this->runReport('agreementSignaturesExpiring', ['parameters' => $named], $viewer), $people), 'personId'), 'Running out: the same.');
        $this->assertSame(self::idsOf([$holder, $outside]), self::sorted(array_column($this->rowsOf($this->runReport('agreementSignatures', ['from' => $this->day(-31), 'to' => $this->day(), 'parameters' => $named], $viewer), $people), 'personId')), 'A signature is a record, whoever it was for.');
    }

    public function test_with_no_agreement_named_each_agreement_required_for_anything_is_read_before_those_the_areas_at_the_top_list(): void
    {
        $listed = $this->agreement();
        $forDoors = $this->agreement();
        $forMembership = $this->agreement();
        $person = $this->people->person();
        $viewer = $this->viewer();
        $agreements = $this->app->make(TestAgreements::class);

        $rows = $this->listedAtTheTop(function () use ($agreements, $forDoors, $forMembership, $person, $viewer): array {
            $agreements->change($forDoors, [AgreementRequiredFor::Access], null);
            $agreements->change($forMembership, [AgreementRequiredFor::Membership], null);

            return $this->rowsOf($this->runReport('agreementStatus', [], $viewer), [$person]);
        }, $listed, $forDoors);
        $this->assertSame([$this->titleOf($forMembership), $this->titleOf($forDoors), $this->titleOf($listed)], array_column($rows, 'agreement'), 'Membership\'s and events\' first, then what a door at the top asks, each once.');
    }

    public function test_with_no_agreement_named_who_is_current_is_told_for_each_agreement_the_areas_at_the_top_list_and_none_where_none_is_listed(): void
    {
        $one = $this->agreement();
        $two = $this->agreement();
        $person = $this->people->person();
        $this->signed($one, $person);
        $viewer = $this->viewer();
        $titles = [$one->id => $this->titleOf($one), $two->id => $this->titleOf($two)];

        $rows = $this->listedAtTheTop(fn (): array => $this->rowsOf($this->runReport('agreementStatus', [], $viewer), [$person]), $one, $two);
        $this->assertSame([[$titles[$one->id], true, null], [$titles[$two->id], false, 'person']], array_map(static fn (array $row): array => [$row['agreement'], $row['current'], $row['stillToSign']], $rows), 'A row for each agreement listed, in the list\'s order, the person\'s id on each.');
        $named = $this->listedAtTheTop(fn (): array => $this->rowsOf($this->runReport('agreementStatus', ['parameters' => ['documentId' => $two->public_id]], $viewer), [$person]), $one, $two);
        $this->assertSame([[$person->public_id, $titles[$two->id], false]], array_map(static fn (array $row): array => [$row['personId'], $row['agreement'], $row['current']], $named), 'The one named alone.');
        $this->assertSame([], $this->listedAtTheTop(fn (): mixed => $this->runReport('agreementStatus', [], $viewer)->json('result.rows')), 'Nothing listed and nothing named finds nothing.');
        foreach ([$this->unknownId()->value, 'not-an-id'] as $id) {
            foreach (['agreementStatus' => [], 'agreementSignatures' => ['from' => $this->day(), 'to' => $this->day()], 'agreementSignaturesExpiring' => []] as $report => $body) {
                $this->assertSame([], $this->runReport($report, [...$body, 'parameters' => ['documentId' => $id]], $viewer)->json('result.rows'), "{$report} finds nothing for {$id}.");
            }
        }
    }

    public function test_with_no_agreement_named_the_signatures_of_each_agreement_the_areas_at_the_top_list_are_given_each_naming_its_agreement(): void
    {
        $one = $this->agreement();
        $two = $this->agreement();
        $other = $this->agreement();
        $person = $this->people->person();
        $this->signed($one, $person, at: $this->daysAgo(2));
        $this->signed($two, $person, at: $this->daysAgo(1));
        $this->signed($other, $person);
        $viewer = $this->viewer();
        $body = ['from' => $this->day(-3), 'to' => $this->day()];

        $rows = $this->listedAtTheTop(fn (): array => $this->rowsOf($this->runReport('agreementSignatures', $body, $viewer), [$person]), $one, $two);
        $this->assertSame([$this->titleOf($two), $this->titleOf($one)], array_column($rows, 'agreement'), 'Newest first; an agreement not listed is not read.');
        $named = $this->rowsOf($this->runReport('agreementSignatures', [...$body, 'parameters' => ['documentId' => $other->public_id]], $viewer), [$person]);
        $this->assertSame([$this->titleOf($other)], array_column($named, 'agreement'));
    }

    public function test_with_no_agreement_named_whose_signature_expires_is_told_for_each_agreement_the_areas_at_the_top_list(): void
    {
        $lasting = $this->agreement(40);
        $longer = $this->agreement(40);
        $person = $this->people->person();
        $this->signed($lasting, $person, at: $this->daysAgo(30));
        $this->signed($longer, $person, at: $this->daysAgo(20));
        $viewer = $this->viewer();

        $rows = $this->listedAtTheTop(fn (): array => $this->rowsOf($this->runReport('agreementSignaturesExpiring', [], $viewer), [$person]), $longer, $lasting);
        $this->assertSame([[$this->titleOf($lasting), $this->day(10)], [$this->titleOf($longer), $this->day(20)]], array_map(static fn (array $row): array => [$row['agreement'], $row['expiresOn']], $rows), 'A row for each agreement, by the day each runs out.');
        $named = $this->rowsOf($this->runReport('agreementSignaturesExpiring', ['parameters' => ['documentId' => $longer->public_id]], $viewer), [$person]);
        $this->assertSame([$this->titleOf($longer)], array_column($named, 'agreement'));
    }

    public function test_a_run_of_the_status_costs_the_same_statements_for_three_people_as_for_thirty(): void
    {
        // A day long before any other test's people, so the run reads the people of this test alone.
        $this->travel(-4000)->days();
        $agreement = $this->agreement();
        $people = [$this->people->person(), $this->people->person(), $this->people->person(16)];
        $this->signed($agreement, $people[0]);
        $definition = $this->app->make(ReportDefinitions::class)->find('agreementStatus');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $day = $days->today();
        $this->travelBack();
        $query = static fn (): ReportQuery => new ReportQuery($day, $day, $days->momentOf($day), ['documentId' => $agreement->public_id]);
        // One run first, uncounted: whatever the process looks up once is looked up before the count.
        $definition->rows($query(), 10_000);
        $before = $this->queriesOf(static fn (): array => $definition->rows($query(), 10_000));
        $this->travel(-4000)->days();
        foreach (range(1, self::MORE_PEOPLE) as $index) {
            $person = $this->people->person($index % 3 === 0 ? 15 : 30);
            if ($index % 2 === 0) {
                $this->signed($agreement, $person);
            }
        }
        $this->travelBack();
        $rows = [];
        $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query(), 10_000);
        });

        $this->assertGreaterThanOrEqual(3 + self::MORE_PEOPLE, count($rows));
        $this->assertSame($before, $after, 'Twenty-seven more people take no read of their own.');
        unset($people);
    }

    /**
     * An agreement's title at its current version, as a row names it.
     *
     * @param  Document  $agreement  The agreement.
     */
    private function titleOf(Document $agreement): string
    {
        return $this->app->make(TestAgreements::class)->currentVersions([$agreement])[$agreement->id]->title;
    }

    /**
     * A person signed in who runs reports and reads everyone's agreements, names and standings.
     *
     * @return array<string, string>
     */
    private function viewer(): array
    {
        [, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);

        return $headers;
    }

    /**
     * The place, the credential shown and who pointed the tablet of each row, sorted by place.
     *
     * @param  list<array<string, mixed>>  $rows  The rows.
     * @return list<array{0: mixed, 1: mixed, 2: mixed}>
     */
    private static function byPlace(array $rows): array
    {
        $cells = array_map(static fn (array $row): array => [$row['place'], $row['credentialType'], $row['pointedBy']], $rows);
        usort($cells, static fn (array $one, array $other): int => strcmp((string) $one[0], (string) $other[0]));

        return $cells;
    }

    /**
     * Some ids, sorted.
     *
     * @param  list<mixed>  $ids  The ids.
     * @return list<mixed>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function queriesOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
