<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Services\Areas\Areas;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\Permissions\RolesReferenceHolder;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Services\SignIn\PersonalTokenScopes;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What a certification that carries permissions asks and allows beside the permission function itself
 * (docs/design.md SEC-2, API-18, API-24, PRM-12, MEM-14, MEM-21): its permissions are an admin's powers,
 * so they ask the second factor and lead its holder to set one up; a personal token carries them, and a
 * narrowed one only with the admin work; a key keeps what it was given once its maker's certification
 * stops counting, and is listed as having outlived its maker meanwhile; and a person whose only source is a certification has their sign-in address changed, and is
 * merged, by a system admin. A certification that carries nothing asks nothing.
 */
final class CertificationPowersTest extends CertificationSourcesTestCase
{
    public function test_a_certifications_permission_asks_for_the_second_factor_while_the_powers_are_not_live(): void
    {
        $area = $this->app->make(Areas::class)->record($this->app->make(AreaFixture::class)->area()->id);
        $this->assertNotNull($area);
        [$holder] = $this->signedIn();
        $this->grantTo($holder, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $this->grantTo($holder, $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area));
        $this->powers->live = false;

        $this->assertRefusedWith('secondFactorNeeded', $this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView));
        $this->assertRefusedWith('secondFactorNeeded', $this->getAuthorizer()->checkAllRecords($this->callerNow($holder), Permission::MembersPersonListView));
        $this->assertRefusedWith('secondFactorNeeded', $this->getAuthorizer()->checkRecord($this->callerNow($holder), Permission::AccessAreaView, $area), 'Within its limit as everywhere.');
        $this->powers->live = true;
        $this->assertTrue($this->getAuthorizer()->checkRecord($this->callerNow($holder), Permission::AccessAreaView, $area));
    }

    public function test_the_sign_in_step_leads_a_holder_of_powers_through_a_certification_alone_to_set_up_a_second_factor(): void
    {
        $powers = $this->people->person();
        $nothing = $this->people->person();
        $this->grantTo($powers, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $this->grantTo($nothing, $this->carrying([]));
        $step = $this->app->make(SecondFactorPagesStep::class);

        $this->assertSame(SecondFactorPagesAddresses::FACTORS, $step->getSetUpStep($powers));
        $this->assertNull($step->getSetUpStep($nothing), 'A certification that carries nothing leads nobody there.');
    }

    public function test_a_personal_token_carries_a_certifications_permissions_and_a_narrowed_one_only_with_the_admin_work(): void
    {
        [$holder] = $this->signedIn();
        [$nothing] = $this->signedIn();
        $this->grantTo($holder, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]));
        $this->grantTo($nothing, $this->carrying([]));

        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $this->callers->withPersonalToken($holder)['headers'])->assertStatus(200);
        $narrowed = $this->callOperation('GET', '/api/v1/people?limit=1', headers: $this->callers->withPersonalToken($holder, [TokenScope::MembersRead])['headers']);
        $narrowed->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $this->callers->withPersonalToken($holder, [TokenScope::MembersRead, TokenScope::RolePowers])['headers'])->assertStatus(200);

        $scopes = $this->app->make(PersonalTokenScopes::class);
        $this->assertTrue($scopes->usable($holder)[TokenScope::RolePowers->value], 'The admin work is offered to a person whose only source is a certification.');
        $this->assertFalse($scopes->usable($nothing)[TokenScope::RolePowers->value], 'A certification that carries nothing offers none.');
    }

    public function test_a_key_keeps_what_it_was_given_once_its_makers_certification_stops_counting_and_is_listed_meanwhile(): void
    {
        $start = now()->toImmutable();
        [$maker] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace]);
        $certification = $this->carrying([Permission::CertificationsCertificationView], validityDays: self::VALIDITY_DAYS);
        $this->grantTo($maker, $certification);
        $permissions = [Permission::CertificationsCertificationView];
        $this->assertSame(IntegrationKeyType::General, $this->app->make(KeyGrantRules::class)->typeOf($this->callerNow($maker), $permissions), 'A maker gives what they hold everywhere through a certification.');
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), $permissions, null, null, $maker->publicId()));
        $keys = $this->app->make(IntegrationKeyService::class);

        $this->callOperation('GET', '/api/v1/certifications?limit=1', headers: KeysAlone::headers($made))->assertStatus(200);
        $this->assertFalse($keys->getStatus($made->key)->outlivesMaker);

        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->callOperation('GET', '/api/v1/certifications?limit=1', headers: KeysAlone::headers($made))->assertStatus(200);
        $this->assertTrue($keys->getStatus($made->key)->outlivesMaker, 'Meanwhile it is listed as having outlived its maker.');

        $this->grantTo($maker, $certification);
        $this->callOperation('GET', '/api/v1/certifications?limit=1', headers: KeysAlone::headers($made))->assertStatus(200);
        $this->assertFalse($keys->getStatus($made->key)->outlivesMaker, 'Renewed, the maker holds it again.');
    }

    public function test_a_key_is_never_given_a_permission_its_maker_holds_only_within_a_limit(): void
    {
        $area = $this->app->make(Areas::class)->record($this->app->make(AreaFixture::class)->area()->id);
        [$maker] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace]);
        $this->grantTo($maker, $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area));

        $refused = $this->app->make(KeyGrantRules::class)->typeOf($this->callerNow($maker), [Permission::AccessAreaView]);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('permissionNotHeld', $refused->code->value);
    }

    public function test_a_person_whose_only_source_is_a_certification_has_their_sign_in_address_changed_and_is_merged_by_a_system_admin(): void
    {
        $holder = $this->people->person();
        $nothing = $this->people->person();
        $plain = $this->people->person();
        $this->grantTo($holder, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $this->grantTo($nothing, $this->carrying([]));
        [$merger] = $this->signedIn([Permission::MembersPersonMerge]);
        $addresses = $this->app->make(SignInAddressRepository::class);
        $merges = $this->app->make(RolesReferenceHolder::class);

        $refused = $addresses->checkChangeForAnother($holder, false);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(['roleHolder', 'This person has admin permissions, so a system admin changes their sign-in address.'], [$refused->code->value, $refused->message]);
        $this->assertNull($addresses->checkChangeForAnother($holder, true), 'A system admin changes it.');
        $this->assertNull($addresses->checkChangeForAnother($nothing, false), 'A certification that carries nothing asks nothing.');

        $refusedMerge = $merges->checkMerge(new PersonMerge($holder, $plain, null, $this->callerNow($merger)));
        $this->assertInstanceOf(Refusal::class, $refusedMerge);
        $this->assertSame(['roleHolder', 'One of the two records has admin permissions, so a system admin merges them.'], [$refusedMerge->code->value, $refusedMerge->message]);
        $this->assertInstanceOf(Refusal::class, $merges->checkMerge(new PersonMerge($plain, $holder, null, $this->callerNow($merger))), 'Either record.');
        $this->assertNull($merges->checkMerge(new PersonMerge($nothing, $plain, null, $this->callerNow($merger))), 'A certification that carries nothing asks nothing.');
    }
}
