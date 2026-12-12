<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\Agreements\AgreementSignature;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Documents\Document;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationRequirements;
use App\Services\Documents\DocumentRepository;
use App\Services\IdentityChecks\IdentityChecks;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use App\Support\Requirements\JoinedRequirement;
use Database\Fixtures\AccessCardFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;

/**
 * A certification is granted only to a person who meets every requirement of its joined list (docs/design.md
 * CERT-15, ACC-30, CERT-4, CERT-7): its own, and, where an area marks it as required, what that area lists and
 * what every area above it lists, each requirement once. The full set, since it is permissions and stands in front
 * of access. Unmet is refused `requirementsNotMet`, naming each certification and what is missing in each type's
 * words, and nothing is written; met is granted. A certification attached without the mark, or only to a retired
 * area, takes nothing from it. The list is judged at a first grant and at a grant after a lapse or a revocation,
 * never at a renewal and never afterwards. The read of a person's requirements answers the same joined list, with
 * where each comes from and the certification it is of, and `joined()` costs the same however many certifications.
 * The clock stands still but where a test moves it on.
 */
final class GrantRequirementsTest extends CertificationsTestCase
{
    private TestAgreements $agreements;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->agreements = $this->app->make(TestAgreements::class);
    }

    public function test_all_met_is_granted_and_unmet_is_refused_naming_what_is_missing_in_each_types_words_with_nothing_written(): void
    {
        $admin = $this->keeper();
        $agreement = $this->agreement();
        $title = $this->titleOf($agreement);
        $card = $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $agreement->public_id], ['type' => 'identityCheck'], ['type' => 'credential', 'accepts' => 'accessCard']]]);
        $badge = $this->certification($admin['headers'], ['requirements' => [['type' => 'credential', 'accepts' => 'badge']]]);
        $either = $this->certification($admin['headers'], ['requirements' => [['type' => 'credential', 'accepts' => 'either']]]);
        $person = $this->people->person();

        $refused = $this->grant($admin['headers'], $person, $card)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame([[
            'id' => $card,
            'name' => $this->nameOf($card),
            'unmetRequirements' => [
                ['type' => 'agreement', 'document' => ['id' => $agreement->public_id, 'title' => $title, 'mustBeSigned' => true], 'accepts' => null],
                ['type' => 'identityCheck', 'document' => null, 'accepts' => null],
                ['type' => 'credential', 'document' => null, 'accepts' => 'accessCard'],
            ],
        ]], self::withoutTags($refused->json('error.certifications')), 'Each requirement by its type and what it names, and nothing of the person\'s records.');
        $this->assertSame("You can't grant {$this->nameOf($card)} until this person has: {$title} signed, an ID check, an access card.", $refused->json('error.message'));
        $this->assertSame("You can't grant {$this->nameOf($badge)} until this person has: a QR badge scanned once.", $this->grant($admin['headers'], $person, $badge)->assertStatus(422)->json('error.message'));
        $this->assertSame("You can't grant {$this->nameOf($either)} until this person has: an access card or a scanned QR badge.", $this->grant($admin['headers'], $person, $either)->assertStatus(422)->json('error.message'));
        $this->assertNothingHeld($person);
        $several = CertificationHoldings::requirementsNotMet([['id' => $card, 'name' => 'One', 'unmetRequirements' => []], ['id' => $badge, 'name' => 'Two', 'unmetRequirements' => []]]);
        $this->assertSame("You can't grant these certifications until this person has what each requires.", $several->message);

        $this->sign($agreement, $person);
        $this->check($person, $admin['person']);
        $this->app->make(AccessCardFixture::class)->assign($person);
        $this->grant($admin['headers'], $person, $card)->assertStatus(200)->assertJsonPath('certification.id', $card);
        $this->grant($admin['headers'], $person, $either)->assertStatus(200);
    }

    public function test_a_marking_area_adds_its_list_and_every_list_above_each_requirement_once_and_one_attached_without_the_mark_adds_nothing(): void
    {
        $admin = $this->keeper();
        [$top, $shop] = $this->chain($admin['headers'], 2);
        $above = $this->agreement();
        $shared = $this->agreement();
        $marked = $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $shared->public_id], ['type' => 'credential', 'accepts' => 'accessCard']]]);
        $attached = $this->certification($admin['headers']);
        $this->setArea($admin['headers'], $top, [], [['type' => 'agreement', 'documentId' => $above->public_id]]);
        $this->setArea($admin['headers'], $shop, [['certificationId' => $marked, 'required' => true], ['certificationId' => $attached, 'required' => false]], [['type' => 'identityCheck'], ['type' => 'agreement', 'documentId' => $shared->public_id]]);
        $person = $this->people->person();

        $refused = $this->grant($admin['headers'], $person, $marked)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame(
            [['identityCheck', null, null], ['agreement', $shared->public_id, null], ['agreement', $above->public_id, null], ['credential', null, 'accessCard']],
            self::named($refused),
            'The nearest area first, then the area above, then its own; the agreement both list is named once.',
        );
        $this->assertNothingHeld($person);
        $this->grant($admin['headers'], $person, $attached)->assertStatus(200)->assertJsonPath('certification.id', $attached);
    }

    public function test_with_the_id_check_on_an_area_alone_a_grant_is_refused_naming_it_and_granted_once_it_is_checked(): void
    {
        $admin = $this->keeper();
        $area = $this->area($admin['headers']);
        $marked = $this->certification($admin['headers']);
        $this->setArea($admin['headers'], $area, [['certificationId' => $marked, 'required' => true]], [['type' => 'identityCheck']]);
        $person = $this->people->person();

        $refused = $this->grant($admin['headers'], $person, $marked)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame([['identityCheck', null, null]], self::named($refused));
        $this->assertSame("You can't grant {$this->nameOf($marked)} until this person has: an ID check.", $refused->json('error.message'));
        $this->assertNothingHeld($person);
        $this->check($person, $admin['person']);
        $this->grant($admin['headers'], $person, $marked)->assertStatus(200);
    }

    public function test_a_retired_marking_area_gives_nothing(): void
    {
        $admin = $this->keeper();
        $area = $this->area($admin['headers']);
        $marked = $this->certification($admin['headers']);
        $this->setArea($admin['headers'], $area, [['certificationId' => $marked, 'required' => true]], [['type' => 'identityCheck']]);
        $person = $this->people->person();
        $this->grant($admin['headers'], $person, $marked)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$area.'?moveTo='.$this->area($admin['headers']), headers: $admin['headers'])->assertStatus(200);

        $this->grant($admin['headers'], $person, $marked)->assertStatus(200);
    }

    public function test_a_requirement_added_changes_nothing_for_a_holder_a_renewal_asks_nothing_and_a_grant_after_a_lapse_is_judged(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers'], ['validityDays' => 30, 'renewalOpensDays' => 10, 'renewableDaysAfterExpiry' => 10, 'renewalMethods' => ['grant']]);
        $first = $this->grant($admin['headers'], $person, $id)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['requirements' => [['type' => 'identityCheck']]], $admin['headers'])->assertStatus(200);

        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$first->json('id'), headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'current')->assertJsonPath('revocation', null);
        $this->travel(25)->days();
        $admin = $this->keeper();
        $this->grant($admin['headers'], $person, $id)->assertStatus(200)->assertJsonPath('id', $first->json('id'))->assertJsonPath('lastGrant.periodStartsOn', $this->day(5));
        $this->travel(60)->days();
        $admin = $this->keeper();
        $grants = $this->stored(CertificationGrant::class)->where('certification_holding_id', $this->stored(CertificationHolding::class)->where('public_id', $first->json('id'))->sole()->id)->count();
        $this->grant($admin['headers'], $person, $id)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');
        $this->assertSame($grants, $this->stored(CertificationGrant::class)->where('certification_holding_id', $this->stored(CertificationHolding::class)->where('public_id', $first->json('id'))->sole()->id)->count(), 'Nothing is written.');
        $this->check($person, $admin['person']);
        $this->grant($admin['headers'], $person, $id)->assertStatus(200)->assertJsonPath('lastGrant.periodStartsOn', $this->day());
    }

    public function test_a_grant_after_a_revocation_is_judged(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers']);
        $first = $this->grant($admin['headers'], $person, $id)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['requirements' => [['type' => 'identityCheck']]], $admin['headers'])->assertStatus(200);

        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$first->json('id').'/revoke', ['reason' => 'Ran the saw without its guard.'], $admin['headers'])->assertStatus(200);

        $this->grant($admin['headers'], $person, $id)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count(), 'No new holding is started.');
        $this->check($person, $admin['person']);
        $this->grant($admin['headers'], $person, $id)->assertStatus(200)->assertJsonPath('state', 'current');
    }

    public function test_a_card_unassigned_before_the_grant_does_not_meet_it_and_a_check_of_an_address_alone_is_no_id_check(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'credential', 'accepts' => 'accessCard'], ['type' => 'identityCheck']]]);
        $person = $this->people->person();
        $this->app->make(AccessCards::class)->unassign($this->app->make(AccessCardFixture::class)->assign($person));
        $this->assertInstanceOf(IdentityCheck::class, $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::ProofOfAddress, ActedBy::person($admin['person'])));

        $refused = $this->grant($admin['headers'], $person, $id)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame([['credential', null, 'accessCard'], ['identityCheck', null, null]], self::named($refused));
        $this->assertNothingHeld($person);
    }

    public function test_the_read_answers_the_joined_list_with_where_each_comes_from_and_the_certification_on_each(): void
    {
        $admin = $this->keeper();
        [$top, $shop] = $this->chain($admin['headers'], 2);
        $above = $this->agreement();
        $one = $this->certification($admin['headers'], ['requirements' => [['type' => 'credential', 'accepts' => 'accessCard']]]);
        $two = $this->certification($admin['headers']);
        $this->setArea($admin['headers'], $top, [], [['type' => 'agreement', 'documentId' => $above->public_id]]);
        $this->setArea($admin['headers'], $shop, [['certificationId' => $one, 'required' => true], ['certificationId' => $two, 'required' => true]], [['type' => 'identityCheck']]);
        $person = $this->people->person();
        $this->check($person, $admin['person']);
        $shopName = (string) $this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('name');
        $topName = (string) $this->callOperation('GET', '/api/v1/areas/'.$top, headers: $admin['headers'])->json('name');

        $read = $this->read($admin['headers'], $person, [$two, $one])->assertStatus(200);

        $this->assertSame([
            [$two, 'identityCheck', null, true, 'area', $shop, $shopName],
            [$two, 'agreement', $above->public_id, false, 'area', $top, $topName],
            [$one, 'identityCheck', null, true, 'area', $shop, $shopName],
            [$one, 'agreement', $above->public_id, false, 'area', $top, $topName],
            [$one, 'credential', null, false, 'certification', $one, $this->nameOf($one)],
        ], array_map(static fn (array $item): array => [$item['certification']['id'], $item['type'], $item['document']['id'] ?? null, $item['met'], $item['from']['type'], $item['from']['id'], $item['from']['name']], (array) $read->json('items')));
        $this->assertSame($this->nameOf($one), $read->json('items.2.certification.name'));
    }

    public function test_the_read_and_the_grant_name_the_same_requirements(): void
    {
        $admin = $this->keeper();
        [$top, $shop] = $this->chain($admin['headers'], 2);
        $above = $this->agreement();
        $own = $this->agreement();
        $ids = [
            $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $own->public_id], ['type' => 'credential', 'accepts' => 'either']]]),
            $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $above->public_id]]]),
            $this->certification($admin['headers']),
        ];
        $this->setArea($admin['headers'], $top, [], [['type' => 'agreement', 'documentId' => $above->public_id], ['type' => 'identityCheck']]);
        $this->setArea($admin['headers'], $shop, [['certificationId' => $ids[0], 'required' => true], ['certificationId' => $ids[1], 'required' => true]], []);
        $person = $this->people->person();
        $this->sign($own, $person);
        $certifications = array_map(fn (string $id): Certification => $this->stored(Certification::class)->where('public_id', $id)->sole(), $ids);

        $lacking = $this->app->make(CertificationHoldings::class)->lackingRequirements([$person], $certifications)[$person->id] ?? [];
        $read = $this->read($admin['headers'], $person, $ids)->assertStatus(200);

        $joined = $this->app->make(CertificationRequirements::class)->joined($certifications);
        $fromGrant = [];
        $fromRead = [];
        foreach ($certifications as $certification) {
            $fromGrant[$certification->public_id] = array_map(static fn (JoinedRequirement $each): int => $each->requirement->id, $lacking[$certification->id] ?? []);
            $fromRead[$certification->public_id] = [];
        }
        $unmetIndex = [];
        foreach ((array) $read->json('items') as $item) {
            $certificationId = $item['certification']['id'];
            $unmetIndex[$certificationId] ??= 0;
            $row = $joined[$this->stored(Certification::class)->where('public_id', $certificationId)->sole()->id][$unmetIndex[$certificationId]++];
            $this->assertSame([$row->requirement->type->value, $row->area === null ? $certificationId : $row->area->public_id], [$item['type'], $item['from']['id']], 'The read follows the joined list.');
            if ($item['met'] === false) {
                $fromRead[$certificationId][] = $row->requirement->id;
            }
        }
        $this->assertSame($fromGrant, $fromRead);
        $this->assertNotSame([], $fromGrant[$ids[0]]);
        $this->assertSame([], $fromGrant[$ids[2]]);
    }

    public function test_the_joined_lists_cost_the_same_statements_for_one_certification_and_for_six(): void
    {
        $admin = $this->keeper();
        $ids = [];
        for ($index = 0; $index < 6; $index++) {
            [$top, $shop] = $this->chain($admin['headers'], 2);
            $ids[] = $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'credential', 'accepts' => 'accessCard']]]);
            $this->setArea($admin['headers'], $top, [], [['type' => 'identityCheck']]);
            $this->setArea($admin['headers'], $shop, [['certificationId' => $id, 'required' => true]], [['type' => 'agreement', 'documentId' => $this->agreement()->public_id]]);
        }
        $certifications = array_map(fn (string $id): Certification => $this->stored(Certification::class)->where('public_id', $id)->sole(), $ids);
        $requirements = $this->app->make(CertificationRequirements::class);
        $requirements->joined([$certifications[0]]);

        $six = [];
        $one = $this->statements(static fn (): array => $requirements->joined([$certifications[0]]));
        $many = $this->statements(static function () use ($requirements, $certifications, &$six): void {
            $six = $requirements->joined($certifications);
        });

        $this->assertSame($one, $many);
        $this->assertSame([3, 3, 3, 3, 3, 3], array_values(array_map(count(...), $six)));
    }

    /**
     * Set an area's certifications and its list of requirements through the operation.
     *
     * @param  array<string, string>  $as  Who sets them.
     * @param  string  $areaId  The area.
     * @param  list<array{certificationId: string, required: bool}>  $certifications  The certifications attached.
     * @param  list<array<string, string>>  $requirements  Its list.
     */
    private function setArea(array $as, string $areaId, array $certifications, array $requirements): void
    {
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$areaId.'/requirements', ['certifications' => $certifications, 'requirements' => $requirements], $as)->assertStatus(200);
    }

    /**
     * Read what some certifications require of a person.
     *
     * @param  array<string, string>  $as  Who reads.
     * @param  Person  $person  The person.
     * @param  list<string>  $ids  The certifications.
     * @return TestResponse<Response>
     */
    private function read(array $as, Person $person, array $ids): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/requirements?certificationId='.implode(',', $ids), headers: $as);
    }

    /**
     * What a refusal names unmet of its one certification: each requirement's type, agreement and credential.
     *
     * @param  TestResponse<Response>  $refused  The refusal.
     * @return list<array{0: mixed, 1: mixed, 2: mixed}>
     */
    private static function named(TestResponse $refused): array
    {
        $certifications = (array) $refused->json('error.certifications');
        self::assertCount(1, $certifications);

        return array_values(array_map(static fn (array $requirement): array => [$requirement['type'], $requirement['document']['id'] ?? null, $requirement['accepts']], (array) $certifications[0]['unmetRequirements']));
    }

    /**
     * That a person holds nothing and was granted nothing.
     *
     * @param  Person  $person  The person.
     */
    private function assertNothingHeld(Person $person): void
    {
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count(), 'Nothing is granted.');
    }

    /**
     * A certification's name.
     *
     * @param  string  $id  The certification.
     */
    private function nameOf(string $id): string
    {
        return $this->stored(Certification::class)->where('public_id', $id)->sole()->name;
    }

    /**
     * An agreement of the test's own.
     */
    private function agreement(): Document
    {
        return $this->agreements->create('Agreement '.$this->ids->next()->value, 'The text.');
    }

    /**
     * The title an agreement stands at.
     *
     * @param  Document  $agreement  The agreement.
     */
    private function titleOf(Document $agreement): string
    {
        return $this->app->make(DocumentRepository::class)->current($agreement)->title;
    }

    /**
     * Sign an agreement's current version for oneself, as the agreements part records it.
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Who signs.
     */
    private function sign(Document $agreement, Person $person): void
    {
        $version = $this->app->make(DocumentRepository::class)->current($agreement);
        $signed = DB::transaction(fn (): AgreementSignature|Refusal => $this->app->make(AgreementSignatures::class)->recordSignature(new RecordSignatureRequest($version, $person, 'Signed Name', AgreementSigningPlace::Portal, null)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);
    }

    /**
     * Record an ID check of a person.
     *
     * @param  Person  $person  The person checked.
     * @param  Person  $by  Who checked it.
     */
    private function check(Person $person, Person $by): void
    {
        $this->assertInstanceOf(IdentityCheck::class, $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::DrivingLicense, ActedBy::person($by)));
    }

    /**
     * How many statements reach the database while something runs.
     *
     * @param  \Closure(): mixed  $run  What runs.
     */
    private function statements(\Closure $run): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $run();

        return $count;
    }
}
