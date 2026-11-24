<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementHolderType;
use App\Enums\Requirements\RequirementType;
use App\Http\Requests\Certifications\GrantCertificationRequest;
use App\Models\Areas\Area;
use App\Models\Areas\AreaCertification;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Certifications\Certifications;
use App\Services\Documents\DocumentBook;
use App\Services\Requirements\Requirements;
use App\Support\Certifications\CertificationFacts;
use App\Support\Permissions\HoldingLimit;
use App\Support\Requirements\RequirementToSet;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Permissions\CertificationSourcesTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Certifications\CarriedPermissions;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * A grant by hand sent past the requirements a person does not meet (docs/design.md CERT-15, CERT-4, PRM-5, PRM-7):
 * only a caller whose roles alone give the permission to grant the certification, held everywhere or under a limit
 * the certification is under, a personal token as its person, or a key that holds the permission itself sends it.
 * Anyone else is refused `permissionNotHeld` and nothing is written, a holder of the permission through a
 * certification, an instructor among them, included. Granted so, the grant records what was unmet, as it stood and
 * in the joined list's order, and the answer of the holding's last grant and the list of its grants give it. Sent
 * false or null it is no override. Sent with nothing unmet, on a renewal, or with everything met, nothing is
 * recorded. The full set, since it is permissions and stands in front of access. The clock is stopped.
 */
final class GrantPastRequirementsTest extends CertificationSourcesTestCase
{
    use CarriedPermissions;

    /** The field that sends a grant past the requirements. */
    private const array OVERRIDE = ['overrideUnmetRequirements' => true];

    /** What granting by hand and reading what was granted ask: seeing the person, granting, and reading holdings. */
    private const array GRANTING = [Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    private TestAgreements $agreements;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->agreements = $this->app->make(TestAgreements::class);
    }

    /**
     * The form requests the operations of the test bind, forgotten after each call.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [GrantCertificationRequest::class];
    }

    public function test_an_instructor_who_grants_through_the_courses_certification_is_refused_and_nothing_is_written(): void
    {
        $instructors = $this->carrying([Permission::CertificationsCertificationHoldingCreate], PermissionsWithin::Course);
        $course = $this->courseTaughtBy($instructors);
        $orientation = $this->certification([new RequirementToSet(RequirementType::IdentityCheck)], course: $course);
        [$guide, $asGuide] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->grantTo($guide, $instructors);
        $waiting = $this->people->person();
        $this->grant($asGuide, $waiting, $orientation)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $refused = $this->grant($asGuide, $waiting, $orientation, self::OVERRIDE);

        $refused->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld')
            ->assertJsonPath('error.message', "You can't grant past missing requirements. An admin who grants certifications through their role can.");
        $this->assertNothingHeld($waiting, $orientation);
    }

    public function test_a_role_grants_past_what_is_unmet_and_the_grant_records_it_on_the_last_grant_and_the_list_of_grants(): void
    {
        $agreement = $this->agreement();
        $title = $this->app->make(DocumentBook::class)->current($agreement)->title;
        $certification = $this->certification([
            new RequirementToSet(RequirementType::Agreement, $agreement),
            new RequirementToSet(RequirementType::IdentityCheck),
            new RequirementToSet(RequirementType::Credential, accepts: CredentialAccepts::AccessCard),
        ]);
        [, $as] = $this->signedIn(self::GRANTING);
        $person = $this->people->person();
        $unmet = [
            ['type' => 'agreement', 'document' => ['id' => $agreement->public_id, 'title' => $title], 'accepts' => null],
            ['type' => 'identityCheck', 'document' => null, 'accepts' => null],
            ['type' => 'credential', 'document' => null, 'accepts' => 'accessCard'],
        ];

        $granted = $this->grant($as, $person, $certification, self::OVERRIDE)->assertStatus(200)->assertJsonPath('state', 'current');

        $this->assertSame($unmet, self::withoutTags($granted->json('lastGrant.unmetRequirements')));
        $this->assertEquals($unmet, $this->grantOf($person, $certification)->unmet_requirements, 'Recorded as it stood, in the joined list\'s order: the column keeps each item\'s fields in an order of its own.');
        $holdingId = (string) $granted->json('id');
        $this->assertSame($unmet, self::withoutTags($this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId, headers: $as)->assertStatus(200)->json('lastGrant.unmetRequirements')));
        $this->assertSame($unmet, self::withoutTags($this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId.'/grants', headers: $as)->assertStatus(200)->json('items.0.unmetRequirements')));
    }

    public function test_with_the_id_check_on_the_marking_area_alone_a_role_grants_past_it_and_the_grant_records_it(): void
    {
        $certification = $this->certification([]);
        $this->markedBy($certification, [new RequirementToSet(RequirementType::IdentityCheck)]);
        [, $as] = $this->signedIn(self::GRANTING);
        $person = $this->people->person();
        $this->grant($as, $person, $certification)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $granted = $this->grant($as, $person, $certification, self::OVERRIDE)->assertStatus(200);

        $this->assertSame([['type' => 'identityCheck', 'document' => null, 'accepts' => null]], self::withoutTags($granted->json('lastGrant.unmetRequirements')));
        $this->assertEquals([['type' => 'identityCheck', 'document' => null, 'accepts' => null]], $this->grantOf($person, $certification)->unmet_requirements);
    }

    public function test_a_role_limited_to_the_certifications_area_grants_past_it_and_one_limited_to_another_area_is_refused(): void
    {
        $fixture = $this->app->make(AreaFixture::class);
        $shop = $fixture->area('Override shop');
        $other = $fixture->area('Override other');
        $certification = $this->certification([new RequirementToSet(RequirementType::IdentityCheck)], area: $this->stored(Area::class)->where('public_id', $shop->id)->sole());
        [$there, $asThere] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->giveWithin($there, [Permission::CertificationsCertificationHoldingCreate], new HoldingLimit(HoldingLimitType::Area, $shop->id));
        [$elsewhere, $asElsewhere] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->giveWithin($elsewhere, [Permission::CertificationsCertificationHoldingCreate], new HoldingLimit(HoldingLimitType::Area, $other->id));
        $this->grantTo($elsewhere, $this->carrying([Permission::CertificationsCertificationHoldingCreate]));
        $refusedTo = $this->people->person();

        $this->grant($asElsewhere, $refusedTo, $certification, self::OVERRIDE)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->grant($asThere, $granted = $this->people->person(), $certification, self::OVERRIDE)->assertStatus(200);

        $this->assertNothingHeld($refusedTo, $certification);
        $this->assertEquals([['type' => 'identityCheck', 'document' => null, 'accepts' => null]], $this->grantOf($granted, $certification)->unmet_requirements);
    }

    public function test_a_key_that_holds_the_permission_grants_past_what_is_unmet_and_one_without_it_is_refused(): void
    {
        $certification = $this->certification([new RequirementToSet(RequirementType::IdentityCheck)]);
        $holds = KeysAlone::make($this->app, $this->people, [...self::GRANTING, Permission::CertificationsCertificationView]);
        $without = KeysAlone::make($this->app, $this->people, [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $refusedTo = $this->people->person();

        $this->grant(KeysAlone::headers($without), $refusedTo, $certification, self::OVERRIDE)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->grant(KeysAlone::headers($holds), $granted = $this->people->person(), $certification, self::OVERRIDE)->assertStatus(200)
            ->assertJsonPath('lastGrant.unmetRequirements.0.type', 'identityCheck');

        $this->assertNothingHeld($refusedTo, $certification);
        $this->assertSame([null, $holds->key->id], [$this->grantOf($granted, $certification)->granted_by_person_id, $this->grantOf($granted, $certification)->granted_by_integration_key_id]);
    }

    public function test_a_personal_token_is_its_person_granted_for_a_role_and_refused_for_a_certification(): void
    {
        $certification = $this->certification([new RequirementToSet(RequirementType::IdentityCheck)]);
        [$byRole, $roleToken] = $this->withPersonalToken(self::GRANTING);
        [$byCertification, $certificationToken] = $this->withPersonalToken([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->grantTo($byCertification, $this->carrying([Permission::CertificationsCertificationHoldingCreate]));
        $refusedTo = $this->people->person();

        $this->grant($certificationToken, $refusedTo, $certification, self::OVERRIDE)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->grant($roleToken, $granted = $this->people->person(), $certification, self::OVERRIDE)->assertStatus(200);

        $this->assertNothingHeld($refusedTo, $certification);
        $this->assertSame($byRole->id, $this->grantOf($granted, $certification)->granted_by_person_id);
        $this->assertEquals([['type' => 'identityCheck', 'document' => null, 'accepts' => null]], $this->grantOf($granted, $certification)->unmet_requirements);
    }

    public function test_sent_false_or_null_it_is_refused_requirements_not_met_as_without_it(): void
    {
        $certification = $this->certification([new RequirementToSet(RequirementType::IdentityCheck)]);
        [, $as] = $this->signedIn(self::GRANTING);
        $person = $this->people->person();

        $this->grant($as, $person, $certification, ['overrideUnmetRequirements' => false])->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');
        $this->grant($as, $person, $certification, ['overrideUnmetRequirements' => null])->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertNothingHeld($person, $certification);
    }

    public function test_sent_with_nothing_unmet_and_a_grant_with_everything_met_record_nothing(): void
    {
        $certification = $this->certification([]);
        [, $as] = $this->signedIn(self::GRANTING);
        $overridden = $this->people->person();
        $met = $this->people->person();

        $this->grant($as, $overridden, $certification, self::OVERRIDE)->assertStatus(200)->assertJsonPath('lastGrant.unmetRequirements', null);
        $this->grant($as, $met, $certification)->assertStatus(200)->assertJsonPath('lastGrant.unmetRequirements', null);

        $this->assertNull($this->grantOf($overridden, $certification)->unmet_requirements);
        $this->assertNull($this->grantOf($met, $certification)->unmet_requirements);
    }

    public function test_an_override_on_a_renewal_records_nothing(): void
    {
        $certification = $this->certification([new RequirementToSet(RequirementType::IdentityCheck)], validityDays: self::VALIDITY_DAYS);
        [$granter, $as] = $this->signedIn(self::GRANTING);
        $person = $this->people->person();
        $this->grant($as, $person, $certification, self::OVERRIDE)->assertStatus(200)->assertJsonPath('lastGrant.unmetRequirements.0.type', 'identityCheck');
        $this->travel(self::VALIDITY_DAYS - self::RENEWAL_OPENS_DAYS + 1)->days();
        [, $as] = $this->signedIn([], $granter);

        $renewed = $this->grant($as, $person, $certification, self::OVERRIDE)->assertStatus(200);

        $renewed->assertJsonPath('lastGrant.unmetRequirements', null);
        $this->assertSame(2, DB::table('certification_grants')->where('certification_holding_id', $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->sole()->id)->count());
        $this->assertNull($this->grantOf($person, $certification)->unmet_requirements);
    }

    public function test_an_override_after_a_revocation_and_after_a_lapse_records_what_is_unmet_again(): void
    {
        $certification = $this->certification([new RequirementToSet(RequirementType::IdentityCheck)], validityDays: self::VALIDITY_DAYS);
        [$granter, $as] = $this->signedIn(self::GRANTING);
        $revoked = $this->people->person();
        $lapsed = $this->people->person();
        $this->grant($as, $revoked, $certification, self::OVERRIDE)->assertStatus(200);
        $this->grant($as, $lapsed, $certification, self::OVERRIDE)->assertStatus(200);
        $first = $this->grantOf($revoked, $certification);
        $this->revoke($this->stored(CertificationHolding::class)->whereKey($first->certification_holding_id)->sole());

        $this->grant($as, $revoked, $certification)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');
        $again = $this->grant($as, $revoked, $certification, self::OVERRIDE)->assertStatus(200);

        $again->assertJsonPath('lastGrant.unmetRequirements.0.type', 'identityCheck');
        $newest = $this->stored(CertificationGrant::class)->where('public_id', $again->json('lastGrant.id'))->sole();
        $this->assertNotSame($first->certification_holding_id, $newest->certification_holding_id, 'A new holding is started.');
        $this->assertEquals([['type' => 'identityCheck', 'document' => null, 'accepts' => null]], self::withoutTags($newest->unmet_requirements));
        $this->assertEquals($first->unmet_requirements, $this->stored(CertificationGrant::class)->whereKey($first->id)->sole()->unmet_requirements, 'The old grant is left as it was.');

        $this->travel(self::VALIDITY_DAYS + self::RENEWABLE_DAYS + 1)->days();
        [, $as] = $this->signedIn([], $granter);
        $this->grant($as, $lapsed, $certification)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');
        $this->grant($as, $lapsed, $certification, self::OVERRIDE)->assertStatus(200)->assertJsonPath('state', 'current')->assertJsonPath('lastGrant.unmetRequirements.0.type', 'identityCheck');

        $this->assertSame(2, DB::table('certification_grants')->where('certification_holding_id', $this->stored(CertificationHolding::class)->where('person_id', $lapsed->id)->where('certification_id', $certification->id)->sole()->id)->count());
        $this->assertEquals([['type' => 'identityCheck', 'document' => null, 'accepts' => null]], $this->grantOf($lapsed, $certification)->unmet_requirements);
    }

    public function test_what_was_unmet_is_given_to_the_holder_and_a_granter_and_null_to_a_household_adult_and_a_viewer(): void
    {
        $certification = $this->certification([new RequirementToSet(RequirementType::IdentityCheck)]);
        ['adult' => $adult, 'minor' => $minor] = $this->people->household();
        [, $granter] = $this->signedIn(self::GRANTING);
        [, $viewer] = $this->signedIn([Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $holder = $this->callers->signedIn($minor)['headers'];
        $relative = $this->callers->signedIn($adult)['headers'];
        $holdingId = (string) $this->grant($granter, $minor, $certification, self::OVERRIDE)->assertStatus(200)->assertJsonPath('lastGrant.unmetRequirements.0.type', 'identityCheck')->json('id');

        foreach (['holder' => [$holder, 'identityCheck'], 'granter' => [$granter, 'identityCheck'], 'household adult' => [$relative, null], 'viewer' => [$viewer, null]] as $who => [$as, $expected]) {
            $read = $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId, headers: $as)->assertStatus(200);
            $grants = $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId.'/grants', headers: $as)->assertStatus(200);
            $listed = $this->callOperation('GET', '/api/v1/people/'.$minor->public_id.'/certificationHoldings', headers: $as)->assertStatus(200);
            $this->assertSame(
                [$expected, $expected, $expected],
                [$read->json('lastGrant.unmetRequirements.0.type'), $grants->json('items.0.unmetRequirements.0.type'), $listed->json('items.0.lastGrant.unmetRequirements.0.type')],
                "What is given to the {$who}.",
            );
            if ($expected === null) {
                $this->assertSame([null, null], [$read->json('lastGrant.unmetRequirements'), $grants->json('items.0.unmetRequirements')], "Null to the {$who}, as for a grant with nothing unmet.");
            }
        }
    }

    /**
     * A certification of the test's own, granted by hand and renewed by a new grant, with its own list of requirements.
     *
     * @param  list<RequirementToSet>  $requirements  Its own list.
     * @param  ?Area  $area  The area it is managed from; null for none.
     * @param  ?Course  $course  The course that grants it; null for none.
     * @param  ?int  $validityDays  How many days a period lasts; null where it never expires.
     */
    private function certification(array $requirements, ?Area $area = null, ?Course $course = null, ?int $validityDays = null): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationFacts('Override certification '.bin2hex(random_bytes(6)), '', $area, $validityDays, self::RENEWAL_OPENS_DAYS, self::RENEWABLE_DAYS, [RenewalMethod::Grant], $course, null, true, requirements: $requirements));
    }

    /**
     * Have an area of the test's own mark a certification as required, with a list of its own.
     *
     * @param  Certification  $certification  The certification.
     * @param  list<RequirementToSet>  $requirements  The area's list.
     */
    private function markedBy(Certification $certification, array $requirements): void
    {
        $area = $this->stored(Area::class)->where('public_id', $this->app->make(AreaFixture::class)->area('Override marking area')->id)->sole();
        DB::transaction(function () use ($area, $certification, $requirements): void {
            (new AreaCertification(['area_id' => $area->id, 'certification_id' => $certification->id, 'required' => true]))->save();
            $this->app->make(Requirements::class)->write(RequirementHolderType::Area, $area->id, $requirements);
        });
    }

    /**
     * An agreement of the test's own.
     */
    private function agreement(): Document
    {
        return $this->agreements->create('Override agreement '.bin2hex(random_bytes(6)), 'The text.');
    }

    /**
     * Grant a certification by hand through the operation, sending the override as given.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  Person  $person  Who is granted it.
     * @param  Certification  $certification  What.
     * @param  array<string, ?bool>  $sent  The fields sent beside the certification and the note.
     * @return TestResponse<Response>
     */
    private function grant(array $as, Person $person, Certification $certification, array $sent = []): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/certificationHoldings', ['certificationId' => $certification->public_id, 'note' => 'Checked one to one.', ...$sent], $as);
    }

    /**
     * The last grant of a person's one holding of a certification.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function grantOf(Person $person, Certification $certification): CertificationGrant
    {
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->sole();

        return $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->orderByDesc('id')->firstOrFail();
    }

    /**
     * That a person holds none of a certification and was granted none.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function assertNothingHeld(Person $person, Certification $certification): void
    {
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->count(), 'Nothing is written.');
    }
}
