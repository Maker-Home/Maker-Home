<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\ItemUnit;
use App\Models\Items\UnitRelease;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Items\RecurringItems;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key confirms a unit found empty (docs/design.md SVC-8, API-22, AUD-1): a key given the
 * permission confirms it once for one press, and the release names the key and no person, with the key as
 * its audit entry's actor. A key without the permission is refused and the unit stays held. A person's
 * release names the person, and so does one by a personal token and one by the frontend's key beside a
 * person's token. Until the migration that keeps the key has run, a key is refused and a person's release
 * is taken.
 */
final class KeyConfirmUnitEmptyTest extends RecurringItemsTestCase
{
    /** What a key, or an admin, who confirms units empty is given. */
    private const array CONFIRMS = [Permission::MembersItemUnitConfirmEmpty, Permission::MembersItemUnitCreate, Permission::MembersItemUnitDelete, Permission::MembersItemUnitEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView];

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

        $first = $this->confirm($unit, $headers)->assertStatus(200)->assertJsonPath('unit.held', false);
        $this->assertSame($first->json(), $this->confirm($unit, $headers)->assertStatus(200)->json(), 'The repeat answers the first.');

        $release = $this->stored(UnitRelease::class)->where('item_unit_id', $unit->id)->sole();
        $this->assertSame([null, $made->key->id], [$release->confirmed_by_person_id, $release->confirmed_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $release->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'unit_releases', $release->id, 'confirmed', $this->people->person()->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_the_unit_stays_held(): void
    {
        $unit = $this->expiredUnit();
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);

        $this->confirm($unit, KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(UnitRelease::class)->where('item_unit_id', $unit->id)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        $units = [$this->expiredUnit(), $this->expiredUnit(), $this->expiredUnit()];
        [$admin, $as] = $this->signedIn(self::CONFIRMS);
        [$owner, $token] = $this->signedInWithPersonalToken(self::CONFIRMS, KeyActorChecks::withFactor($this->app, $this->people));
        [$beside, $besideAs] = $this->signedIn(self::CONFIRMS);
        $frontend = [...$besideAs, ...KeyActorChecks::frontendKey($this->app)];

        foreach ([[$as, $admin], [$token, $owner], [$frontend, $beside]] as $n => [$headers, $person]) {
            $this->confirm($units[$n], $headers)->assertStatus(200);

            $release = $this->stored(UnitRelease::class)->where('item_unit_id', $units[$n]->id)->sole();
            $this->assertSame([$person->id, null], [$release->confirmed_by_person_id, $release->confirmed_by_integration_key_id]);
        }
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_release_is_taken(): void
    {
        $unit = $this->expiredUnit();
        $other = $this->expiredUnit();
        $made = KeysAlone::make($this->app, $this->people, self::CONFIRMS);
        [$admin, $as] = $this->signedIn(self::CONFIRMS);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE unit_releases DROP COLUMN confirmed_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(RecurringItems::class);

            $this->confirm($unit, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->assertSame(0, $this->stored(UnitRelease::class)->where('item_unit_id', $unit->id)->count());

            $this->confirm($other, $as)->assertStatus(200);
            $this->assertSame($admin->id, $this->stored(UnitRelease::class)->where('item_unit_id', $other->id)->sole()->confirmed_by_person_id);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
            $this->app->forgetInstance(RecurringItems::class);
        }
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
