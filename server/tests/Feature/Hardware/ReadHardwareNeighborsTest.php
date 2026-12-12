<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Requests\Hardware\ListHardwareRequest;
use App\Http\Requests\Hardware\ReadHardwareNeighborsRequest;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\RoleDefinition;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * readHardwareNeighbors (docs/design.md ADM-1, HW-5, PRM-5): a piece's place in the list of hardware under
 * the list's own filters, by name. What every neighbors read shares (the pager's neighbors and the answer)
 * is proven once, elsewhere; this holds what is this read's own: the pieces on either side are those the
 * list gives beside it under the same filters, and one a filter keeps out holds its place; a steward whose
 * holding is limited to an area steps through that area's hardware alone, and a piece outside it is refused
 * as reading it is; a caller without the list's permission is refused as the list refuses them, and a key
 * given the permission steps as a person does; and the call takes the list's filters and nothing else.
 */
final class ReadHardwareNeighborsTest extends KeyActsTestCase
{
    public function test_the_pieces_on_either_side_are_those_beside_it_in_the_list_under_its_filters(): void
    {
        [, $as] = $this->signedIn(self::manages());
        $here = $this->area($as);
        $elsewhere = $this->area($as);
        $made = [$this->add($as, 'Bench reader', $here), $this->add($as, 'Annex reader', $here), $this->add($as, 'Clean room reader', $here)];
        $outside = $this->add($as, 'Back door', $elsewhere);
        $filter = '?areaId='.$here;

        $listed = array_map(static fn (mixed $row): string => (string) ((array) $row)['id'], (array) $this->callOperation('GET', '/api/v1/hardware'.$filter, headers: $as)->assertStatus(200)->json('items'));
        $placed = $this->callOperation('GET', $this->path($made[0]).$filter, headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $left = $this->callOperation('GET', $this->path($outside).$filter, headers: $as)->assertStatus(200);

        $this->assertSame([$made[1], $made[0], $made[2]], $listed, 'The list holds the area\'s pieces by name.');
        $this->assertSame([$made[1], 'Annex reader', $made[2], 'Clean room reader', 2, 3, true], [$placed->json('previous.id'), $placed->json('previous.name'), $placed->json('next.id'), $placed->json('next.name'), $placed->json('place'), $placed->json('totalSize'), $placed->json('inList')], 'Its neighbors are the list\'s, each named by its name.');
        $this->assertSame([$made[1], $made[0], false, null], [$left->json('previous.id'), $left->json('next.id'), $left->json('inList'), $left->json('place')], 'A piece the filter keeps out keeps its place by its name.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_a_steward_steps_through_their_own_areas_hardware_alone_and_a_piece_outside_is_refused_as_reading_it(): void
    {
        [, $admin] = $this->signedIn(self::manages());
        $own = $this->area($admin);
        $other = $this->area($admin);
        $first = $this->add($admin, 'Aardvark steward reader', $own);
        $second = $this->add($admin, 'Aardvark steward reader 2', $own);
        $outside = $this->add($admin, 'Aardvark outside reader', $other);
        $steward = $this->steward($own);

        $listed = (array) $this->callOperation('GET', '/api/v1/hardware?limit=200', headers: $steward)->assertStatus(200)->json('items');
        $placed = $this->callOperation('GET', $this->path($first), headers: $steward)->assertStatus(200);
        $read = $this->callOperation('GET', '/api/v1/hardware/'.$outside, headers: $steward)->assertStatus(403);
        $refused = $this->callOperation('GET', $this->path($outside), headers: $steward);

        $this->assertSame([2, null, $second], [$placed->json('totalSize'), $placed->json('previous'), $placed->json('next.id')], 'The steward\'s list holds their own area\'s pieces alone, and the piece outside is never a neighbor.');
        $this->assertCount(2, $listed, 'As the list gives them.');
        $this->assertSame($read->json(), $refused->json(), 'A piece outside their area is refused as reading it refuses it.');
    }

    public function test_a_caller_without_the_lists_permission_is_refused_as_the_list_refuses_them_and_a_key_given_it_steps(): void
    {
        [, $admin] = $this->signedIn(self::manages());
        $piece = $this->add($admin, 'Front door', $this->area($admin));
        [, $without] = $this->signedIn([Permission::AccessAreaView]);
        $key = $this->key([Permission::AccessHardwareView]);

        $list = $this->callOperation('GET', '/api/v1/hardware', headers: $without)->assertStatus(403);
        $this->callOperation('GET', $this->path($piece), headers: $without)->assertStatus(403)->assertJsonPath('error.code', $list->json('error.code'))->assertJsonPath('error.permission', 'access.hardware.view');
        $this->callOperation('GET', $this->path($piece), headers: KeysAlone::headers($key))->assertStatus(200)->assertJsonPath('inList', true);
    }

    public function test_an_unknown_piece_is_not_found_and_the_read_takes_the_lists_filters_alone(): void
    {
        [, $as] = $this->signedIn(self::manages());
        $piece = $this->add($as, 'Side door', $this->area($as));

        $this->callOperation('GET', $this->path('Kq7mZx2NvR9tLb4WpY8sHd'), headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', $this->path($piece).'?type=reader&state=offline', headers: $as)->assertStatus(200);
        foreach (['?limit=2', '?cursor=abc', '?state=asleep', '?sort=name'] as $query) {
            $this->callOperation('GET', $this->path($piece).$query, headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        }
    }

    /**
     * The form requests the test's calls bind, forgotten after each call.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [AddHardwareRequest::class, CreateAreaRequest::class, ListHardwareRequest::class, ReadHardwareNeighborsRequest::class];
    }

    /**
     * Every permission of the access area a role may hold: what an admin who manages hardware and areas holds.
     *
     * @return list<Permission>
     */
    private static function manages(): array
    {
        return array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->area() === Area::Access && $permission->isGrantable()));
    }

    /**
     * The read's path for a piece.
     *
     * @param  string  $id  The piece's id.
     */
    private function path(string $id): string
    {
        return '/api/v1/hardware/'.$id.'/neighbors';
    }

    /**
     * Add an area through the operation, its id.
     *
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function area(array $as): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.bin2hex(random_bytes(4)), 'parentId' => null], $as)->assertStatus(201)->json('id');
    }

    /**
     * Add a reader located in an area through the operation, its id.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $name  What it is called.
     * @param  string  $areaId  The area it is located in.
     */
    private function add(array $as, string $name, string $areaId): string
    {
        return (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => $name, 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $areaId]], $as)->assertStatus(201)->json('id');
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
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.bin2hex(random_bytes(4)), self::manages()));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system(), new GrantLimit(HoldingLimitType::Area, $areaId)));

        return $headers;
    }
}
