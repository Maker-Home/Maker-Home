<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\Api\Caller;
use App\Support\Permissions\HoldingLimit;
use Illuminate\Support\Once;
use Tests\Feature\Hardware\HardwareTestCase;

/**
 * Who sets a check-in tablet up with its preset (docs/design.md HW-3, HW-11, HW-12, PRM-12):
 * `makeIntegrationKey` gives a key only what its maker holds by a role with no limit, so a system admin sets
 * one up, and so does a steward in their own area whose role holds the preset's four permissions, and the key
 * holds making a signature request for every record and checking in for none; a maker whose roles do not
 * hold making a signature request is refused, and nothing is made.
 */
final class TabletSetUpByPermissionTest extends HardwareTestCase
{
    /** @var list<string> The check-in tablet's preset, as its key is answered. */
    private const array PRESET_KEYS = ['events.eventCheckIn.create', 'events.eventRegistrationSearch.view', 'events.checkInSignatureRequest.create', 'events.signatureRequest.create'];

    public function test_a_system_admin_sets_a_tablet_up_and_its_key_holds_both(): void
    {
        $signedIn = $this->callers->admin();
        $this->app->make(SystemAdmins::class)->make($signedIn['person']);
        $tablet = $this->tablet($signedIn['headers'], null);

        $made = $this->setUpWithKey($signedIn['headers'], $tablet, HardwareType::CheckInTablet, $this->ending())->assertStatus(201)
            ->assertJsonPath('integrationKey.permissions', self::PRESET_KEYS);

        $this->assertHoldsTheSignatureRequest((string) $made->json('integrationKey.id'));
    }

    public function test_a_steward_sets_a_tablet_up_in_their_own_area_and_its_key_holds_both(): void
    {
        $keeper = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $own = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $keeper['headers'])->assertStatus(201)->json('id');
        $tablet = $this->tablet($keeper['headers'], $own);
        $steward = $this->steward($own, HardwareType::CheckInTablet->permissions());

        $made = $this->setUpWithKey($steward, $tablet, HardwareType::CheckInTablet, $this->ending())->assertStatus(201)
            ->assertJsonPath('integrationKey.permissions', self::PRESET_KEYS)
            ->assertJsonPath('integrationKey.permissionsHeld', self::PRESET_KEYS);

        $this->assertHoldsTheSignatureRequest((string) $made->json('integrationKey.id'));
    }

    public function test_a_maker_whose_roles_do_not_give_the_signature_request_is_refused(): void
    {
        $keeper = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $own = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $keeper['headers'])->assertStatus(201)->json('id');
        $tablet = $this->tablet($keeper['headers'], $own);
        $before = $this->stored(IntegrationKey::class)->count();

        $this->setUpWithKey($this->steward($own, array_values(array_filter(HardwareType::CheckInTablet->permissions(), static fn (Permission $permission): bool => $permission !== Permission::EventsSignatureRequestCreate))), $tablet, HardwareType::CheckInTablet, $this->ending())->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');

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
     * A person signed in whose role with no limit makes integration keys, may export personal data, and
     * holds the events permissions named, and who holds every permission of Access within one area.
     *
     * @param  string  $areaId  The area's id.
     * @param  list<Permission>  $events  The events permissions their role with no limit holds.
     * @return array<string, string> Their headers.
     */
    private function steward(string $areaId, array $events): array
    {
        $steward = $this->admin([Permission::SystemIntegrationKeyCreate, Permission::ReportsReportRunExportPersonalData, ...$events]);
        $this->grantPermissions($steward['person'], self::everyPermissionOf([Area::Access]), new HoldingLimit(HoldingLimitType::Area, $areaId));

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
        $this->assertNotTrue($answer->holdsForEveryRecord($caller, Permission::EventsEventCheckInCreate));
    }
}
