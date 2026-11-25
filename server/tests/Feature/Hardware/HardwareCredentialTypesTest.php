<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Requests\Hardware\SetHardwareCredentialTypesRequest;
use App\Models\Hardware\Hardware;
use App\Models\Permissions\RoleGrant;
use App\Services\Hardware\CredentialTypesColumn;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What a reader reads (docs/design.md ACC-24, HW-5, SEC-59, API-22, AUD-1): `PUT
 * /hardware/{hardwareId}/credentialTypes` sets the whole list, one to four types each once, behind a
 * recent reauthentication, and the same types in another order write nothing; `addHardware` takes the
 * list or starts from the type's own. A caller without the permission, a steward outside their area, a
 * retired piece and a field out of shape are refused. An integration key given the permission sets it and
 * is the audit entry's actor; a personal token and the frontend's key beside a person's token act as the
 * person. Until the migration that keeps the list has run, a piece is added with none chosen and a choice
 * is refused as unavailable.
 */
final class HardwareCredentialTypesTest extends KeyActsTestCase
{
    /** The codes a camera reads, which a reader starts from. */
    private const array CODES = ['badge', 'classPass'];

    public function test_an_admin_sets_what_a_reader_reads_and_the_same_types_in_another_order_write_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        $pieceId = $this->add($as)->assertJsonPath('credentialTypes', self::CODES)->json('id');
        $updates = $this->updates($pieceId);

        $this->set($pieceId, ['accessCard', 'badge'], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $pieceId)->assertJsonPath('credentialTypes', ['badge', 'accessCard']);
        $this->set($pieceId, ['badge', 'accessCard'], $as)->assertStatus(200)->assertJsonPath('credentialTypes', ['badge', 'accessCard']);

        $this->assertSame($updates + 1, $this->updates($pieceId), 'One change, one audit entry; the repeat wrote nothing.');
        $this->assertSame(['badge', 'accessCard'], $this->stored(Hardware::class)->where('public_id', $pieceId)->sole()->credential_types);
        $this->callOperation('GET', '/api/v1/hardware/'.$pieceId, headers: $as)->assertStatus(200)->assertJsonPath('credentialTypes', ['badge', 'accessCard']);
    }

    public function test_adding_takes_the_types_chosen_or_starts_from_the_types_own(): void
    {
        [, $as] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);

        $this->add($as, ['credentialTypes' => ['accessCard', 'badge', 'classPass']])->assertJsonPath('credentialTypes', ['badge', 'classPass', 'accessCard']);
        $this->add($as, ['credentialTypes' => ['accessCard']])->assertJsonPath('credentialTypes', ['accessCard']);
        $this->add($as)->assertJsonPath('credentialTypes', self::CODES);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader of nothing', 'type' => 'reader', 'credentialTypes' => []], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_a_list_out_of_shape_is_refused_naming_the_field_and_nothing_changes(): void
    {
        [, $as] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        $pieceId = (string) $this->add($as)->json('id');
        $updates = $this->updates($pieceId);

        foreach ([
            'none' => [],
            'a type twice' => ['badge', 'badge'],
            'four' => ['badge', 'classPass', 'accessCard', 'badge'],
            'a type not in the catalogue' => ['phone'],
            'a text in place of a list' => 'badge',
            'a list keyed by name' => ['first' => 'badge'],
        ] as $what => $types) {
            $this->callOperationFromRead('PUT', $this->path($pieceId), ['credentialTypes' => $types], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
            $this->assertSame($updates, $this->updates($pieceId), $what);
        }
        $this->callOperationFromRead('PUT', $this->path($pieceId), [], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PUT', $this->path($pieceId), ['credentialTypes' => ['badge'], 'name' => 'Other'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertSame(self::CODES, $this->stored(Hardware::class)->where('public_id', $pieceId)->sole()->credential_types);
    }

    public function test_it_asks_the_permission_a_recent_reauthentication_and_a_piece_that_is_not_retired(): void
    {
        [, $as] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        [, $viewer] = $this->signedIn([Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);
        $pieceId = (string) $this->add($as)->json('id');

        $this->set($pieceId, ['accessCard'], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->set($pieceId, ['accessCard'], $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->set('Kq7mZx2NvR9tLb4WpY8sHd', ['accessCard'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$pieceId, headers: $as)->assertStatus(200);
        $this->set($pieceId, ['accessCard'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame(self::CODES, $this->stored(Hardware::class)->where('public_id', $pieceId)->sole()->credential_types);
    }

    public function test_a_steward_sets_what_hardware_in_their_area_reads_and_hardware_outside_it_is_refused(): void
    {
        [, $admin] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit]);
        $own = $this->area($admin);
        $other = $this->area($admin);
        $inside = (string) $this->add($admin, ['location' => ['type' => 'area', 'id' => $own]])->json('id');
        $outside = (string) $this->add($admin, ['location' => ['type' => 'area', 'id' => $other]])->json('id');
        $steward = $this->steward($own);

        $this->set($inside, ['accessCard'], $steward)->assertStatus(200)->assertJsonPath('credentialTypes', ['accessCard']);
        $this->set($outside, ['accessCard'], $steward)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(self::CODES, $this->stored(Hardware::class)->where('public_id', $outside)->sole()->credential_types);
    }

    public function test_a_key_given_the_permission_sets_it_and_is_the_audit_entrys_actor_and_one_without_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        $pieceId = (string) $this->add($as)->json('id');
        $made = $this->key([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        $without = $this->key([Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);

        $this->set($pieceId, ['accessCard'], KeysAlone::headers($without))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->set($pieceId, ['badge', 'accessCard'], KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('credentialTypes', ['badge', 'accessCard']);

        $this->assertActorIsTheKey($pieceId, $made);
        $piece = $this->stored(Hardware::class)->where('public_id', $pieceId)->sole();
        $this->assertSame(['badge', 'accessCard'], $piece->credential_types);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_act_as_the_person(): void
    {
        [, $as] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        $pieceId = (string) $this->add($as)->json('id');
        [$owner, $token] = $this->withPersonalToken([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        [$beside, $besideHeaders] = $this->besideFrontendKey([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);

        $this->set($pieceId, ['accessCard'], $token)->assertStatus(200);
        $this->assertSame([$owner->public_id, null], $this->newestActor($pieceId));
        $this->set($pieceId, ['badge'], $besideHeaders)->assertStatus(200);
        $this->assertSame([$beside->public_id, null], $this->newestActor($pieceId));
    }

    public function test_while_the_column_is_pending_a_piece_is_added_with_none_chosen_and_a_choice_is_unavailable(): void
    {
        [, $as] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        $pieceId = (string) $this->add($as)->json('id');

        $this->whileColumnIsPending('hardware', 'credential_types', [CredentialTypesColumn::class, HardwareService::class, HardwareAnswers::class], function () use ($as, $pieceId): void {
            // A route keeps the controller it made, so each is made again and asks the column afresh, as a new process would.
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
            $this->add($as)->assertJsonPath('credentialTypes', self::CODES);
            $this->assertUnavailable($this->callOperation('POST', '/api/v1/hardware', ['name' => 'Card reader', 'type' => 'reader', 'credentialTypes' => ['accessCard']], $as));
            $this->assertUnavailable($this->set($pieceId, ['accessCard'], $as));
            $this->callOperation('GET', '/api/v1/hardware/'.$pieceId, headers: $as)->assertStatus(200)->assertJsonPath('credentialTypes', self::CODES);
        });
    }

    /**
     * The form requests the operations of the test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [AddHardwareRequest::class, SetHardwareCredentialTypesRequest::class, CreateAreaRequest::class];
    }

    /**
     * Add a reader through the operation.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $more  Fields beside its name and type.
     * @return TestResponse<Response>
     */
    private function add(array $as, array $more = []): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.bin2hex(random_bytes(4)), 'type' => 'reader', ...$more], $as)->assertStatus(201);
    }

    /**
     * Set what a piece reads through the operation.
     *
     * @param  string  $pieceId  The piece's id.
     * @param  list<string>  $types  The types.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function set(string $pieceId, array $types, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', $this->path($pieceId), ['credentialTypes' => $types], $as);
    }

    /**
     * The operation's path for a piece.
     *
     * @param  string  $pieceId  The piece's id.
     */
    private function path(string $pieceId): string
    {
        return '/api/v1/hardware/'.$pieceId.'/credentialTypes';
    }

    /**
     * How many audit entries say a piece was changed.
     *
     * @param  string  $pieceId  The piece's id.
     */
    private function updates(string $pieceId): int
    {
        return DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $pieceId)->where('action', 'updated')->count();
    }

    /**
     * Who the newest audit entry of a piece names: the person and the key.
     *
     * @param  string  $pieceId  The piece's id.
     * @return array{0: mixed, 1: mixed}
     */
    private function newestActor(string $pieceId): array
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $pieceId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);

        return [$entry->actor_person_id, $entry->actor_integration_key_id];
    }

    /**
     * An area at the top, made through the operation.
     *
     * @param  array<string, string>  $as  The headers of who makes it.
     * @return string Its id.
     */
    private function area(array $as): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.bin2hex(random_bytes(4)), 'parentId' => null], $as)->assertStatus(201)->json('id');
    }

    /**
     * A person signed in whose role, every permission of access a role may hold and nothing else, is limited
     * to one area.
     *
     * @param  string  $areaId  The area's id.
     * @return array<string, string> Their headers.
     */
    private function steward(string $areaId): array
    {
        [$person, $headers] = $this->signedIn();
        $access = array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->area() === Area::Access && $permission->roleMayHold()));
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.bin2hex(random_bytes(4)), $access));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $areaId)));

        return $headers;
    }
}
