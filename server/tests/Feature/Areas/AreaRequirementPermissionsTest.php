<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area as CatalogueArea;
use App\Enums\Catalogue\Level;
use App\Models\Areas\Area;
use App\Models\Requirements\Requirement;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may read and write an area's list of requirements (docs/design.md ACC-30, PRM-5, API-22): the read gives
 * it to a holder of the view permission and to an area's steward for their area and every area inside it, and
 * answers another area as one that does not exist; a person with neither is refused the permission. The write
 * asks the manage permission, a recent reauthentication and the tag the caller read: a role holder and a steward
 * within their area write it, a steward is answered not found outside it, and each missing part is refused with
 * its code, writing nothing. An integration key holding the permission writes it, and a personal token writes
 * it as its person. The clock stands still.
 */
final class AreaRequirementPermissionsTest extends AreasTestCase
{
    /** The list each write sends. */
    private const array LIST = [['type' => 'identityCheck']];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_viewer_and_a_steward_within_their_area_read_it_another_area_is_not_found_and_nobody_else_reads_it(): void
    {
        $admin = $this->manager();
        [$building, $own, $inside] = $this->chain($admin['headers'], 3);
        $sibling = $this->area($admin['headers'], $building);
        $this->set($admin['headers'], $building, self::LIST)->assertStatus(200);
        $viewer = $this->admin([CatalogueArea::Access->value => Level::View]);
        $steward = $this->steward($own);
        $nobody = $this->callers->signedIn();

        $this->callOperation('GET', '/api/v1/areas/'.$own, headers: $viewer['headers'])->assertStatus(200)->assertJsonPath('requirements.0.from.id', $building);
        foreach ([$own, $inside] as $id) {
            $this->callOperation('GET', '/api/v1/areas/'.$id, headers: $steward['headers'])->assertStatus(200)->assertJsonPath('requirements.0.type', 'identityCheck');
        }
        $missing = $this->callOperation('GET', '/api/v1/areas/'.$this->ids->next()->value, headers: $steward['headers'])->assertStatus(404);
        foreach ([$sibling, $building] as $id) {
            $this->assertSame($missing->json('error'), $this->callOperation('GET', '/api/v1/areas/'.$id, headers: $steward['headers'])->assertStatus(404)->json('error'));
        }
        $this->callOperation('GET', '/api/v1/areas/'.$own, headers: $nobody['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_role_holder_and_a_steward_within_their_area_write_it_and_a_steward_outside_it_and_a_person_without_the_permission_do_not(): void
    {
        $admin = $this->manager();
        [$building, $own, $inside] = $this->chain($admin['headers'], 3);
        $sibling = $this->area($admin['headers'], $building);
        $steward = $this->steward($own);
        $nobody = $this->callers->signedIn();

        $this->set($admin['headers'], $building, self::LIST)->assertStatus(200)->assertJsonPath('requirements.0.type', 'identityCheck');
        foreach ([$own, $inside] as $id) {
            $this->set($steward['headers'], $id, self::LIST)->assertStatus(200)->assertJsonPath('requirements.0.from', null);
        }
        $tag = $this->withTagOf('/api/v1/areas/'.$sibling, $admin['headers'])['If-Match'];
        $this->callOperation('PUT', '/api/v1/areas/'.$sibling.'/requirements', ['certifications' => [], 'requirements' => self::LIST], [...$steward['headers'], 'If-Match' => $tag])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PUT', '/api/v1/areas/'.$sibling.'/requirements', ['certifications' => [], 'requirements' => self::LIST], [...$nobody['headers'], 'If-Match' => $tag])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame([], $this->rowsOf($sibling), 'Nothing was written where the caller may not write.');
    }

    public function test_a_write_without_a_recent_reauthentication_without_a_tag_or_with_a_stale_one_is_refused_and_writes_nothing(): void
    {
        $admin = $this->manager();
        $id = $this->area($admin['headers']);
        $read = $this->withTagOf('/api/v1/areas/'.$id, $admin['headers']);

        $this->reauthentications->given = false;
        $this->callOperation('PUT', '/api/v1/areas/'.$id.'/requirements', ['certifications' => [], 'requirements' => self::LIST], $read)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->callOperation('PUT', '/api/v1/areas/'.$id.'/requirements', ['certifications' => [], 'requirements' => self::LIST], $admin['headers'])->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
        $this->assertSame([], $this->rowsOf($id));

        $this->callOperation('PUT', '/api/v1/areas/'.$id.'/requirements', ['certifications' => [], 'requirements' => self::LIST], $read)->assertStatus(200);
        $this->callOperation('PUT', '/api/v1/areas/'.$id.'/requirements', ['certifications' => [], 'requirements' => []], $read)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertCount(1, $this->rowsOf($id), 'The stale write wrote nothing.');
    }

    public function test_an_integration_key_holding_the_permission_and_a_personal_token_as_its_person_write_it(): void
    {
        $maker = $this->admin([CatalogueArea::System->value => Level::Manage, CatalogueArea::Access->value => Level::Manage]);
        $id = $this->area($maker['headers']);
        $key = $this->withKey($this->makeKey($maker['headers'], ['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit'])['key']);
        $token = $this->callers->withPersonalToken($maker['person'])['headers'];

        $this->set($key, $id, self::LIST)->assertStatus(200)->assertJsonPath('requirements.0.type', 'identityCheck');
        $this->set($token, $id, [])->assertStatus(200)->assertJsonPath('requirements', []);
    }

    /**
     * Set an area's list through the operation, with its tag as the caller reads it now, and no certifications.
     *
     * @param  array<string, string>  $as  Who sets it.
     * @param  string  $id  The area.
     * @param  list<array<string, string>>  $requirements  The list.
     * @return TestResponse<Response>
     */
    private function set(array $as, string $id, array $requirements): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/areas/'.$id.'/requirements', ['certifications' => [], 'requirements' => $requirements], $as);
    }

    /**
     * The public ids of an area's requirement rows.
     *
     * @param  string  $id  The area.
     * @return list<string>
     */
    private function rowsOf(string $id): array
    {
        $key = $this->stored(Area::class)->where('public_id', $id)->value('id');

        return array_values(array_map('strval', $this->stored(Requirement::class)->where('area_id', $key)->pluck('public_id')->all()));
    }
}
