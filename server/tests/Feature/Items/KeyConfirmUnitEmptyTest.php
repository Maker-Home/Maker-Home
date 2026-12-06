<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\ItemUnit;
use App\Models\Items\UnitRelease;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key confirms a unit found empty (docs/design.md SVC-8, API-22, AUD-1): a key given the
 * permission confirms it once for one press, and the release names the key and no person, with the key as its
 * audit entry's actor. A key without the permission is refused and the unit stays held.
 */
final class KeyConfirmUnitEmptyTest extends RecurringItemsTestCase
{
    /** What a key, or an admin, who confirms units empty is given. */
    private const array CONFIRMS = [Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_key_confirms_a_unit_empty_once_and_the_release_names_the_key(): void
    {
        $unit = $this->expiredUnit();
        $made = KeysAlone::make($this->app, $this->people, self::CONFIRMS);
        $headers = KeysAlone::headers($made);

        $first = $this->confirm($unit, $headers)->assertStatus(200)->assertJsonPath('unit.state', 'free');
        $this->assertSame($first->json(), $this->confirm($unit, $headers)->assertStatus(200)->json(), 'The repeat answers the first.');

        $release = $this->stored(UnitRelease::class)->where('item_unit_id', $unit->id)->sole();
        $this->assertSame([null, $made->key->id], [$release->confirmed_by_person_id, $release->confirmed_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $release->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'unit_releases', $release->id, 'confirmed', $this->people->person()->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_the_unit_stays_held(): void
    {
        $unit = $this->expiredUnit();
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);

        $this->confirm($unit, KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(UnitRelease::class)->where('item_unit_id', $unit->id)->count());
    }

    /**
     * A unit of a holding given a year ago and never paid again, so it is expired and its unit still held.
     */
    private function expiredUnit(): ItemUnit
    {
        $member = $this->member();
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        $this->holdings->given($member, $this->yearly($item), $this->people->person());
        $this->travelTo(now()->addYears(2));

        return $unit;
    }

    /**
     * Confirm a unit empty through the API.
     *
     * @param  ItemUnit  $unit  The unit.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function confirm(ItemUnit $unit, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/itemUnits/'.$unit->public_id.'/confirmEmpty', null, $headers);
    }
}
