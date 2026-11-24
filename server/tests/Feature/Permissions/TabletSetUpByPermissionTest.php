<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Once;
use Tests\Feature\Hardware\HardwareTestCase;

/**
 * Who sets a check-in tablet up with its preset (docs/design.md HW-3, HW-12, PRM-12): `makeIntegrationKey`
 * gives a key only what its maker holds by a role with no limit, so a system admin sets one up, and so does a
 * steward in their own area whose role gives the events area at edit, and the key holds both checking in and
 * making a signature request; a maker whose roles do not give making a signature request is refused, and
 * nothing is made.
 */
final class TabletSetUpByPermissionTest extends HardwareTestCase
{
    public function test_a_system_admin_sets_a_tablet_up_and_its_key_holds_both(): void
    {
        $signedIn = $this->callers->admin();
        $this->app->make(SystemAdmins::class)->make($signedIn['person']);
        $tablet = $this->tablet($signedIn['headers'], null);

        $made = $this->setUpWithKey($signedIn['headers'], $tablet, HardwareType::CheckInTablet, $this->ending())->assertStatus(201)
            ->assertJsonPath('integrationKey.permissions', ['events.checkInSignatureRequest.create', 'events.checkInTablet.create', 'events.checkInTablet.delete', 'events.checkInTablet.view', 'events.eventCheckIn.create', 'events.eventRegistrationSearch.view', 'events.signatureRequest.create']);

        $this->assertHoldsTheSignatureRequest((string) $made->json('integrationKey.id'));
    }

    public function test_a_steward_sets_a_tablet_up_in_their_own_area_and_its_key_holds_both(): void
    {
        $keeper = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $own = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $keeper['headers'])->assertStatus(201)->json('id');
        $tablet = $this->tablet($keeper['headers'], $own);
        $steward = $this->steward($own, Level::Edit);

        $made = $this->setUpWithKey($steward, $tablet, HardwareType::CheckInTablet, $this->ending())->assertStatus(201)
            ->assertJsonPath('integrationKey.permissions', ['events.checkInSignatureRequest.create', 'events.checkInTablet.create', 'events.checkInTablet.delete', 'events.checkInTablet.view', 'events.eventCheckIn.create', 'events.eventRegistrationSearch.view', 'events.signatureRequest.create'])
            ->assertJsonPath('integrationKey.permissionsHeld', ['events.checkInSignatureRequest.create', 'events.checkInTablet.create', 'events.checkInTablet.delete', 'events.checkInTablet.view', 'events.eventCheckIn.create', 'events.eventRegistrationSearch.view', 'events.signatureRequest.create']);

        $this->assertHoldsTheSignatureRequest((string) $made->json('integrationKey.id'));
    }

    public function test_a_maker_whose_roles_do_not_give_the_signature_request_is_refused(): void
    {
        $keeper = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $own = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $keeper['headers'])->assertStatus(201)->json('id');
        $tablet = $this->tablet($keeper['headers'], $own);
        $before = $this->stored(IntegrationKey::class)->count();

        $this->setUpWithKey($this->steward($own, Level::View), $tablet, HardwareType::CheckInTablet, $this->ending())->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');

        $this->assertSame($before, $this->stored(IntegrationKey::class)->count(), 'Nothing is made.');
    }

    /**
     * Add a check-in tablet through the operation, in an area or nowhere.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $areaId  The area's id; null for none.
     * @return string The tablet's id.
     */
    private function tablet(array $as, ?string $areaId): string
    {
        $body = ['name' => 'Tablet '.$this->ids->next()->value, 'type' => 'checkInTablet', ...($areaId === null ? [] : ['location' => ['type' => 'area', 'id' => $areaId]])];

        return (string) $this->callOperation('POST', '/api/v1/hardware', $body, $as)->assertStatus(201)->json('id');
    }

    /**
     * A person signed in whose access at manage is limited to one area, and whose role with no limit manages
     * the integration keys, may export personal data, and gives the events area at a level.
     *
     * @param  string  $areaId  The area's id.
     * @param  Level  $events  The events area's level.
     * @return array<string, string> Their headers.
     */
    private function steward(string $areaId, Level $events): array
    {
        $steward = $this->admin([Area::System->value => Level::Manage, Area::Events->value => $events], [Permission::ReportsReportRunExportPersonalData]);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Access ? Level::Manage : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($steward['person'], $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $areaId)));

        return $steward['headers'];
    }

    /**
     * The end a key that reads personal data must carry.
     *
     * @return array{expiresAt: string}
     */
    private function ending(): array
    {
        return ['expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * Assert that a key holds making a signature request for every record, and checking in for none, as a
     * tablet pointed at no class does.
     *
     * @param  string  $keyId  The key's public id.
     */
    private function assertHoldsTheSignatureRequest(string $keyId): void
    {
        Once::flush();
        $key = $this->stored(IntegrationKey::class)->where('public_id', $keyId)->sole();
        $caller = new Caller(CredentialType::IntegrationKey, integrationKeyId: $key->publicId());
        $answer = $this->app->make(PermissionAnswer::class);

        $this->assertTrue($answer->holdsForEveryRecord($caller, Permission::EventsSignatureRequestCreate));
        $this->assertNotTrue($answer->holdsForEveryRecord($caller, Permission::EventsCheckInMake));
    }
}
