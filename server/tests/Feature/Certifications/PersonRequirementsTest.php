<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\SignIn\SignInFactor;
use App\Models\Agreements\AgreementSignature;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Documents\Document;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\AccessCards\AccessCards;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Documents\DocumentRepository;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Api\ResponsePeople;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Database\Fixtures\AccessCardFixture;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What some certifications require of a person, and whether they meet each now (docs/design.md CERT-15, PRM-5):
 * the full set, since it is permissions and stands in front of access. Each requirement is met or not as the
 * person's records stand at the read, with nothing kept: an agreement while they are current in it, a minor's
 * two parts included; an ID check while one is on record; an access card while one is assigned; a badge while an
 * enrollment not revoked has been used; either by either. Only a caller who may grant the certification to the
 * person reads it: a role everywhere or within its area, a key by its own permissions, a personal token as its
 * person, a token narrowed to the certifications among them; anyone else is refused, a certification out of
 * reach is not found, a person out of reach is refused as one who does not exist is, and a deleted
 * certification is not there. Naming
 * none, it is the onboarding tool's read: a caller who may act on the person in one of its steps, as a key that
 * may assign an access card, reads what entering requires and nothing else, and a member is refused. The ids are
 * one to ten, each once, and a program is named only where they are not. The read counts the person
 * as their other reads do, a key's read is recorded as a key's read of personal data is, and it costs the same
 * number of statements however many certifications it names. The clock stands still.
 */
final class PersonRequirementsTest extends CertificationsTestCase
{
    use KeyActs;

    private TestAgreements $agreements;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->agreements = $this->app->make(TestAgreements::class);
    }

    public function test_an_agreement_is_met_while_current_and_not_when_never_signed_expired_or_a_minor_has_one_part(): void
    {
        $admin = $this->keeper();
        $agreement = $this->agreements->create('Agreement '.$this->ids->next()->value, 'The text.', [], 30);
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $agreement->public_id]]]);
        $signed = $this->people->person();
        $never = $this->people->person();
        $expired = $this->people->person();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        ['guardian' => $otherGuardian, 'minor' => $both] = $this->people->guardianAndMinor(15);
        $this->sign($agreement, $expired);
        $this->travel(31)->days();
        $admin = $this->keeper();
        $this->sign($agreement, $signed);
        $this->sign($agreement, $minor, $guardian);
        $this->sign($agreement, $both, $otherGuardian);
        $this->sign($agreement, $both);

        $met = [];
        foreach (['signed' => $signed, 'never' => $never, 'expired' => $expired, 'one part' => $minor, 'both parts' => $both] as $who => $person) {
            $met[$who] = $this->metOf($admin['headers'], $person, [$id])[0];
        }

        $this->assertSame(['signed' => [true], 'never' => [false], 'expired' => [false], 'one part' => [false], 'both parts' => [true]], $met);
        $answer = $this->read($admin['headers'], $signed, [$id])->assertStatus(200);
        $name = $this->callOperation('GET', '/api/v1/certifications/'.$id, headers: $admin['headers'])->json('name');
        $this->assertSame([[
            'certification' => ['id' => $id, 'name' => $name],
            'certifications' => [['id' => $id, 'name' => $name]],
            'type' => 'agreement', 'document' => ['id' => $agreement->public_id, 'title' => $this->app->make(DocumentRepository::class)->current($agreement)->title, 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null], 'accepts' => null, 'met' => true,
            'from' => ['type' => 'certification', 'id' => $id, 'name' => $name],
        ]], self::withoutTags($answer->json('items')), 'Nothing of the record behind it.');
        $this->assertSame($signed->public_id, $answer->json('person.id'));
    }

    public function test_an_id_check_is_met_while_one_is_on_record(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $checked = $this->people->person();
        $unchecked = $this->people->person();
        $this->assertInstanceOf(IdentityCheck::class, $this->app->make(IdentityChecks::class)->record($checked, IdentityDocumentType::DrivingLicense, ActedBy::person($admin['person'])));

        $this->assertSame([[true]], $this->metOf($admin['headers'], $checked, [$id]));
        $this->assertSame([[false]], $this->metOf($admin['headers'], $unchecked, [$id]));
    }

    public function test_an_access_card_is_met_while_one_is_assigned_now(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'credential', 'accepts' => 'accessCard']]]);
        $assigned = $this->people->person();
        $unassigned = $this->people->person();
        $none = $this->people->person();
        $cards = $this->app->make(AccessCardFixture::class);
        $cards->assign($assigned);
        $this->app->make(AccessCards::class)->unassign($cards->assign($unassigned));

        $this->assertSame([[true]], $this->metOf($admin['headers'], $assigned, [$id]));
        $this->assertSame([[false]], $this->metOf($admin['headers'], $unassigned, [$id]));
        $this->assertSame([[false]], $this->metOf($admin['headers'], $none, [$id]));
    }

    public function test_a_badge_is_met_while_an_enrollment_not_revoked_has_been_used(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'credential', 'accepts' => 'badge']]]);
        $used = $this->people->person();
        $neverUsed = $this->people->person();
        $revoked = $this->people->person();
        $this->badge($used, true);
        $this->badge($neverUsed, false);
        $this->app->make(BadgeEnrollments::class)->revoke($this->badge($revoked, true));

        $this->assertSame([[true]], $this->metOf($admin['headers'], $used, [$id]));
        $this->assertSame([[false]], $this->metOf($admin['headers'], $neverUsed, [$id]));
        $this->assertSame([[false]], $this->metOf($admin['headers'], $revoked, [$id]));
    }

    public function test_a_badge_is_met_only_by_one_enrollment_both_used_and_not_revoked(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'credential', 'accepts' => 'badge']]]);
        $person = $this->people->person();
        $this->app->make(BadgeEnrollments::class)->revoke($this->badge($person, true));
        $this->badge($person, false);

        $this->assertSame([[false]], $this->metOf($admin['headers'], $person, [$id]), 'One enrollment used then revoked and another never used meet nothing.');
    }

    public function test_either_is_met_by_a_card_or_by_a_used_badge_and_not_by_neither(): void
    {
        $admin = $this->keeper();
        $agreement = $this->agreements->create('Agreement '.$this->ids->next()->value, 'The text.');
        $either = $this->certification($admin['headers'], ['requirements' => [['type' => 'identityCheck'], ['type' => 'credential', 'accepts' => 'either'], ['type' => 'agreement', 'documentId' => $agreement->public_id]]]);
        $plain = $this->certification($admin['headers']);
        $byCard = $this->people->person();
        $byBadge = $this->people->person();
        $neither = $this->people->person();
        $this->app->make(AccessCardFixture::class)->assign($byCard);
        $this->badge($byBadge, true);
        $this->badge($neither, false);

        $this->assertSame([[false, true, false], []], $this->metOf($admin['headers'], $byCard, [$either, $plain]));
        $this->assertSame([[], [false, true, false]], $this->metOf($admin['headers'], $byBadge, [$plain, $either]));
        $order = $this->read($admin['headers'], $byBadge, [$either, $plain])->assertStatus(200);
        $this->assertSame(['identityCheck', 'credential', 'agreement'], array_column((array) $order->json('items'), 'type'), 'In the order of the list.');
        $this->assertSame([[false, false, false]], $this->metOf($admin['headers'], $neither, [$either]));
    }

    public function test_a_role_everywhere_and_within_its_area_reads_it_and_another_areas_certification_is_not_found(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $ours = $this->certification($admin['headers'], ['areaId' => $shop, 'requirements' => [['type' => 'identityCheck']]]);
        $theirs = $this->certification($admin['headers'], ['areaId' => $this->area($admin['headers'])]);
        $steward = $this->limited(HoldingLimitType::Area, $shop);
        $person = $this->people->person();

        $this->read($admin['headers'], $person, [$ours, $theirs])->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.from.id', $ours);
        $this->read($steward['headers'], $person, [$ours])->assertStatus(200)->assertJsonPath('items.0.met', false);
        $refused = $this->read($steward['headers'], $person, [$ours, $theirs])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame(['certificationId'], array_keys((array) $refused->json('error.fields')));
        $unknown = $this->read($steward['headers'], $person, [$this->ids->next()->value])->assertStatus(422);
        $this->assertSame([$refused->json('error.message'), $refused->json('error.fields')], [$unknown->json('error.message'), $unknown->json('error.fields')], 'Out of reach reads as not there.');
        $this->grant($steward['headers'], $person, $theirs)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_deleted_certification_is_answered_as_one_not_there(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $person = $this->people->person();
        $this->read($admin['headers'], $person, [$id])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$id, null, $admin['headers'])->assertStatus(200);

        $deleted = $this->read($admin['headers'], $person, [$id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $unknown = $this->read($admin['headers'], $person, [$this->ids->next()->value])->assertStatus(422);
        $this->assertSame([$unknown->json('error.message'), $unknown->json('error.fields')], [$deleted->json('error.message'), $deleted->json('error.fields')]);
    }

    public function test_a_steward_who_may_not_see_the_person_is_answered_as_for_nobody(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $id = $this->certification($admin['headers'], ['areaId' => $shop]);
        $blind = $this->limited(HoldingLimitType::Area, $shop, seesPeople: false);

        $this->read($blind['headers'], $this->people->person(), [$id])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->read($blind['headers'], $this->ids->next()->value, [$id])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_caller_with_no_permission_to_grant_is_refused(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers']);
        $member = $this->callers->signedIn();
        $viewer = KeysAlone::make($this->app, $this->people, [Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonListView]);

        $this->read($member['headers'], $member['person'], [$id])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.personList.view');
        $this->read(KeysAlone::headers($viewer), $this->people->person(), [$id])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_key_holding_the_permission_and_a_personal_token_as_its_person_read_it(): void
    {
        $keeper = $this->keeper($this->personWithFactor());
        $id = $this->certification($keeper['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $person = $this->people->person();
        $key = KeysAlone::make($this->app, $this->people, [Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView, Permission::MembersPersonListView]);
        $token = $this->callers->withPersonalToken($keeper['person'])['headers'];

        foreach (['a key' => KeysAlone::headers($key), 'a personal token' => $token] as $who => $headers) {
            $read = $this->read($headers, $person, [$id]);
            $this->assertSame(200, $read->getStatusCode(), $who.': '.$read->getContent());
            $this->assertSame([$person->public_id, false], [$read->json('person.id'), $read->json('items.0.met')], $who);
        }
    }

    public function test_a_key_that_may_open_onboarding_reads_what_entering_requires_alone_and_naming_a_certification_is_refused_as_before(): void
    {
        $admin = $this->keeper();
        $top = $this->area($admin['headers']);
        $entering = $this->certification($admin['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $other = $this->certification($admin['headers'], ['requirements' => [['type' => 'credential', 'accepts' => 'accessCard']]]);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$top.'/requirements', ['certifications' => [['certificationId' => $entering, 'required' => true]]], $admin['headers'])->assertStatus(200);
        $person = $this->people->person();
        $onboards = KeysAlone::make($this->app, $this->people, [Permission::AccessAccessCardCreate, Permission::MembersPersonView, Permission::MembersPersonListView]);

        $tool = $this->callOperation('GET', $this->requirementsOf($person), headers: KeysAlone::headers($onboards))->assertStatus(200);
        $read = array_column((array) $tool->json('certifications'), 'id');
        $this->assertContains($entering, $read);
        $this->assertNotContains($other, $read, 'Only what the tool grants.');
        $ours = array_values(array_filter((array) $tool->json('items'), static fn (array $item): bool => in_array($entering, array_column($item['certifications'], 'id'), true)));
        $this->assertSame([['identityCheck', false]], array_map(static fn (array $item): array => [$item['type'], $item['met']], $ours), 'A key that holds a step for everyone is shown whether each is met.');
        $this->read(KeysAlone::headers($onboards), $person, [$other])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.create');
        $this->read(KeysAlone::headers($onboards), $person, [$entering])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.create');
        $program = $this->callOperation('GET', $this->requirementsOf($person).'?programId='.$this->ids->next()->value, headers: KeysAlone::headers($onboards))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame(['programId'], array_keys((array) $program->json('error.fields')));
        $this->grant(KeysAlone::headers($onboards), $person, $entering)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $member = $this->callers->signedIn();
        $this->callOperation('GET', $this->requirementsOf($member['person']), headers: $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_token_narrowed_to_the_certifications_reads_what_it_may_grant_and_not_the_tools_read(): void
    {
        // A keeper who may act in no step of the tool: assigning an access card is one.
        $keeper = $this->callers->admin($this->personWithFactor());
        $this->grantPermissions($keeper['person'], [...self::everyPermissionOf([Area::Access, Area::Certifications], [Permission::AccessAccessCardCreate]), Permission::MembersPersonView, Permission::MembersPersonListView]);
        $id = $this->certification($keeper['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $person = $this->people->person();
        $certifications = $this->callers->withPersonalToken($keeper['person'], [TokenScope::CertificationsChange, TokenScope::RolePowers])['headers'];
        $members = $this->callers->withPersonalToken($keeper['person'], [TokenScope::MembersRead, TokenScope::AccessChange, TokenScope::RolePowers])['headers'];

        $withoutAdminWork = $this->callers->withPersonalToken($keeper['person'], [TokenScope::CertificationsChange])['headers'];

        $this->read($certifications, $person, [$id])->assertStatus(200)->assertJsonPath('items.0.met', false);
        $this->read($withoutAdminWork, $person, [$id])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', $this->requirementsOf($person), headers: $certifications)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->read($members, $person, [$id])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', $this->requirementsOf($person), headers: $members)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.identityCheck.create');
    }

    public function test_a_required_certification_asks_what_entering_requires_refusing_its_grant_and_listing_it_among_the_tools_steps(): void
    {
        $admin = $this->keeper();
        $top = $this->area($admin['headers']);
        $entering = $this->certification($admin['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$top.'/requirements', ['certifications' => [['certificationId' => $entering, 'required' => true]]], $admin['headers'])->assertStatus(200);
        $forDoors = $this->agreements->create('Building rules '.bin2hex(random_bytes(3)), 'Read this first.');
        $forSessions = $this->agreements->create('Class rules '.bin2hex(random_bytes(3)), 'Read this first.');
        $person = $this->people->person();
        $onboards = KeysAlone::make($this->app, $this->people, [Permission::AccessAccessCardCreate, Permission::MembersPersonView, Permission::MembersPersonListView]);

        $this->agreements->whileRequired([[$forDoors, [AgreementRequiredFor::Access]], [$forSessions, [AgreementRequiredFor::Events]]], function () use ($admin, $entering, $forDoors, $person, $onboards): void {
            $refused = $this->grant($admin['headers'], $person, $entering)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');
            $this->assertSame([['agreement', $forDoors->public_id], ['identityCheck', null]], array_map(static fn (array $one): array => [$one['type'], $one['document']['id'] ?? null], (array) $refused->json('error.certifications.0.unmetRequirements')), 'What entering requires first, then its own; nothing required for events alone.');
            $tool = $this->callOperation('GET', $this->requirementsOf($person), headers: KeysAlone::headers($onboards))->assertStatus(200);
            $ours = array_values(array_filter((array) $tool->json('items'), static fn (array $item): bool => in_array($entering, array_column($item['certifications'], 'id'), true)));
            $this->assertSame([['agreement', $forDoors->public_id, false, 'area'], ['identityCheck', null, false]], array_map(static fn (array $item): array => $item['type'] === 'agreement' ? [$item['type'], $item['document']['id'] ?? null, $item['met'], $item['from']['type']] : [$item['type'], null, $item['met']], $ours), 'The tool\'s steps list it first, as an area\'s, each requirement once whichever certification names it first.');
        });
    }

    public function test_a_person_with_the_starting_role_employee_reads_the_tools_read_shown_whether_each_is_met(): void
    {
        $admin = $this->keeper();
        $top = $this->area($admin['headers']);
        $entering = $this->certification($admin['headers'], ['requirements' => [['type' => 'identityCheck'], ['type' => 'credential', 'accepts' => 'accessCard']]]);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$top.'/requirements', ['certifications' => [['certificationId' => $entering, 'required' => true]]], $admin['headers'])->assertStatus(200);
        $person = $this->people->person();
        $employee = $this->callers->signedIn();
        $role = $this->app->make(RoleGrantReader::class)->inUse()->where('starting_key', StartingRoles::keyOf('Employee'))->orderBy('id')->first();
        $this->assertInstanceOf(Role::class, $role);
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($employee['person'], $role, null, ActedBy::system()));
        $this->app->make(SignInSessionRepository::class)->verifyFactor($employee['session'], SignInFactor::AuthenticatorCode);

        $tool = $this->callOperation('GET', $this->requirementsOf($person), headers: $employee['headers'])->assertStatus(200);

        $ours = array_values(array_filter((array) $tool->json('items'), static fn (array $item): bool => in_array($entering, array_column($item['certifications'], 'id'), true)));
        $this->assertSame([['identityCheck', false], ['credential', false]], array_map(static fn (array $item): array => [$item['type'], $item['met']], $ours), 'A role that holds a step for everyone is shown each, the card among them.');
        $this->read($employee['headers'], $person, [$entering])->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.create');
    }

    public function test_a_narrowed_token_opens_the_tools_read_only_by_a_step_its_choice_gives(): void
    {
        $assigner = $this->callers->admin($this->personWithFactor());
        $this->grantPermissions($assigner['person'], [Permission::MembersPersonView, Permission::MembersPersonListView, Permission::AccessAccessCardCreate]);
        $person = $this->people->person();
        $membersOnly = $this->callers->withPersonalToken($assigner['person'], [TokenScope::MembersRead, TokenScope::RolePowers])['headers'];
        $withAccess = $this->callers->withPersonalToken($assigner['person'], [TokenScope::MembersRead, TokenScope::AccessRead, TokenScope::RolePowers])['headers'];

        $this->callOperation('GET', $this->requirementsOf($person), headers: $withAccess)->assertStatus(200);
        $this->callOperation('GET', $this->requirementsOf($person), headers: $membersOnly)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_ids_are_one_to_ten_each_once(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers']);
        $eleven = implode(',', array_map(fn (): string => $this->ids->next()->value, range(1, 11)));

        foreach (['empty' => '', 'eleven' => $eleven, 'one twice' => "{$id},{$id}", 'not an id' => 'nothing'] as $what => $ids) {
            $refused = $this->callOperation('GET', $this->requirementsOf($person).'?certificationId='.$ids, headers: $admin['headers']);
            $this->assertSame([400, 'invalidArgument'], [$refused->getStatusCode(), $refused->json('error.code')], $what);
            $this->assertArrayHasKey('certificationId', (array) $refused->json('error.fields'), $what);
        }
        $both = $this->callOperation('GET', $this->requirementsOf($person).'?certificationId='.$id.'&programId='.$this->ids->next()->value, headers: $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertArrayHasKey('programId', (array) $both->json('error.fields'), 'A program only where no certification is named.');
    }

    public function test_the_read_counts_the_person_as_a_read_of_their_record_and_is_not_stored(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $other = $this->certification($admin['headers']);
        $person = $this->people->person();
        $this->grant($admin['headers'], $person, $other)->assertStatus(200);

        $read = $this->read($admin['headers'], $person, [$id, $other])->assertStatus(200);

        $this->assertSame([$person->public_id], $this->peopleIn($read), 'Counted once, as the person.');
        $this->assertStringContainsString('no-store', (string) $read->headers->get('Cache-Control'));
    }

    public function test_reading_ten_costs_the_same_fixed_number_of_statements_as_reading_one(): void
    {
        $admin = $this->keeper();
        $person = $this->people->person();
        $agreement = $this->agreements->create('Agreement '.$this->ids->next()->value, 'The text.');
        $ids = [];
        foreach (range(1, 10) as $n) {
            $ids[] = $this->certification($admin['headers'], ['requirements' => [['type' => 'agreement', 'documentId' => $agreement->public_id], ['type' => 'identityCheck'], ['type' => 'credential', 'accepts' => 'either']]]);
        }
        $this->read($admin['headers'], $person, [$ids[0]])->assertStatus(200);

        $one = $this->statements(fn (): TestResponse => $this->read($admin['headers'], $person, [$ids[0]])->assertStatus(200));
        $ten = $this->statements(fn (): TestResponse => $this->read($admin['headers'], $person, $ids)->assertStatus(200)->assertJsonCount(30, 'items'));

        $this->assertSame($one, $ten, 'The certifications are found in one statement and their lists read in one.');
    }

    /**
     * Read what some certifications require of a person.
     *
     * @param  array<string, string>  $as  Who reads.
     * @param  Person|string  $person  The person, or an id in their place.
     * @param  list<string>  $ids  The certifications.
     * @return TestResponse<Response>
     */
    private function read(array $as, Person|string $person, array $ids): TestResponse
    {
        return $this->callOperation('GET', $this->requirementsOf($person).'?certificationId='.implode(',', $ids), headers: $as);
    }

    /**
     * Whether a person meets each requirement of each certification, as the read answers it.
     *
     * @param  array<string, string>  $as  Who reads.
     * @param  Person  $person  The person.
     * @param  list<string>  $ids  The certifications.
     * @return list<list<bool>>
     */
    private function metOf(array $as, Person $person, array $ids): array
    {
        $read = $this->read($as, $person, $ids)->assertStatus(200);
        $met = array_fill_keys($ids, []);
        foreach ((array) $read->json('items') as $item) {
            $this->assertIsArray($item);
            $this->assertContains($item['from']['id'], $ids);
            $this->assertSame('certification', $item['from']['type']);
            $met[$item['from']['id']][] = $item['met'];
        }
        $this->assertSame($ids, array_keys($met), 'In the order sent.');

        return array_values($met);
    }

    /**
     * The path of what certifications require of a person.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    private function requirementsOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/requirements';
    }

    /**
     * Sign an agreement's current version, as the agreements part records it.
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian who signs; null where the person does.
     */
    private function sign(Document $agreement, Person $person, ?Person $guardian = null): void
    {
        $version = $this->app->make(DocumentRepository::class)->current($agreement);
        $signed = DB::transaction(fn (): AgreementSignature|Refusal => $this->app->make(AgreementSignatures::class)->recordSignature(new RecordSignatureRequest($version, $person, 'Signed Name', AgreementSigningPlace::Portal, $guardian)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);
    }

    /**
     * Enroll a phone for a person, and have its badge accepted once where asked.
     *
     * @param  Person  $person  The person.
     * @param  bool  $used  Whether its badge is accepted once.
     */
    private function badge(Person $person, bool $used): BadgeEnrollment
    {
        $enrollments = $this->app->make(BadgeEnrollments::class);
        $enrollment = $enrollments->enroll($person, PhoneKey::make()->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        if ($used) {
            $enrollments->claimUse($enrollment->id, now()->subSecond()->toDateTimeImmutable(), now()->toDateTimeImmutable());
        }

        return $enrollment;
    }

    /**
     * The people an answer was counted as holding, by their public ids.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return list<string>
     */
    private function peopleIn(TestResponse $response): array
    {
        $this->assertInstanceOf(Request::class, $response->baseRequest);

        return array_keys(ResponsePeople::classesOf($response->baseRequest));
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
