<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Places\OutOfServiceMarkRequest;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Tools\Tools;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;

/**
 * An integration key takes a tool and an area out of service (docs/design.md ACC-12, API-22, AUD-1): a key
 * given the permission marks each, the mark names the key and no person, with the key as the audit entry's
 * actor, and putting it back in service clears both. A key without the permission is refused and nothing is
 * marked. A person's mark names the person, and so does one by a personal token and one by the frontend's
 * key beside a person's token. Until the migrations that keep the key have run, a key is refused and a
 * person's mark is taken.
 */
final class KeyOutOfServiceTest extends KeyActsTestCase
{
    /** What a key, or an admin, who marks places is given. */
    private const array MARKS = [Permission::AccessAreaReturnToService, Permission::AccessAreaTakeOutOfService, Permission::AccessToolReturnToService, Permission::AccessToolTakeOutOfService, Permission::AccessToolView, Permission::AccessAreaView];

    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [OutOfServiceMarkRequest::class];
    }

    public function test_a_key_marks_a_tool_and_an_area_and_the_mark_names_the_key_until_it_is_lifted(): void
    {
        $made = $this->key(self::MARKS);
        $tool = $this->tool();
        $area = $this->area();

        foreach ([$tool, $area] as $place) {
            $this->mark($place, $made)->assertStatus(200)->assertJsonPath('inService', false);
            $this->mark($place, $made)->assertStatus(200);

            $stored = $this->reread($place);
            $this->assertSame([null, $made->key->id], [$stored->getAttribute('out_of_service_by_person_id'), $stored->getAttribute('out_of_service_by_integration_key_id')]);
            $this->assertActorIsTheKey((string) $stored->getAttribute('public_id'), $made);
            KeyColumnChecks::assertHeld($this, $this->app, $stored->getTable(), (int) $stored->getKey(), 'out_of_service', $this->people->person()->id);

            $this->callOperationFromRead('POST', $this->path($place, 'returnToService'), headers: $this->headersOf($made))->assertStatus(200)->assertJsonPath('inService', true);
            $back = $this->reread($place);
            $this->assertSame([null, null], [$back->getAttribute('out_of_service_by_person_id'), $back->getAttribute('out_of_service_by_integration_key_id')]);
        }
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_marked(): void
    {
        $made = $this->key([Permission::AccessToolView, Permission::AccessAreaView]);

        foreach ([$this->tool(), $this->area()] as $place) {
            $this->mark($place, $made)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

            $this->assertNull($this->reread($place)->getAttribute('out_of_service_since'));
        }
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        [$admin, $as] = $this->signedIn(self::MARKS);
        [$owner, $token] = $this->withPersonalToken(self::MARKS);
        [$beside, $besideHeaders] = $this->besideFrontendKey(self::MARKS);

        foreach ([[$as, $admin], [$token, $owner], [$besideHeaders, $beside]] as [$headers, $person]) {
            foreach ([$this->tool(), $this->area()] as $place) {
                $this->mark($place, $headers)->assertStatus(200);

                $stored = $this->reread($place);
                $this->assertSame([$person->id, null], [$stored->getAttribute('out_of_service_by_person_id'), $stored->getAttribute('out_of_service_by_integration_key_id')]);
            }
        }
    }

    public function test_while_the_columns_are_pending_a_key_is_refused_and_a_persons_mark_is_taken(): void
    {
        $made = $this->key(self::MARKS);
        [$admin, $as] = $this->signedIn(self::MARKS);

        foreach ([['tools', $this->tool(), $this->tool(), Tools::class], ['areas', $this->area(), $this->area(), Areas::class]] as [$table, $place, $other, $service]) {
            $this->whileColumnIsPending($table, 'out_of_service_by_integration_key_id', [$service], function () use ($made, $as, $admin, $place, $other): void {
                $this->assertUnavailable($this->mark($place, $made));
                $this->mark($other, $as)->assertStatus(200);

                $this->assertNull($this->reread($place)->getAttribute('out_of_service_since'));
                $this->assertSame($admin->id, $this->reread($other)->getAttribute('out_of_service_by_person_id'));
            });
        }
    }

    /**
     * A tool in service, made for the test.
     */
    private function tool(): Tool
    {
        return $this->app->make(Tools::class)->create('Saw '.bin2hex(random_bytes(4)), null);
    }

    /**
     * An area in service, made for the test.
     */
    private function area(): Area
    {
        $area = $this->app->make(Areas::class)->create('Room '.bin2hex(random_bytes(4)), null, null);
        $this->assertInstanceOf(Area::class, $area);

        return $area;
    }

    /**
     * Take a place out of service through the API.
     *
     * @param  Tool|Area  $place  The place.
     * @param  MadeKey|array<string, string>  $as  The key, or the headers of a person's call.
     * @return TestResponse<Response>
     */
    private function mark(Tool|Area $place, MadeKey|array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', $this->path($place, 'takeOutOfService'), ['reason' => 'Belt off'], $as instanceof MadeKey ? $this->headersOf($as) : $as);
    }

    /**
     * The path of a custom method on a place.
     *
     * @param  Tool|Area  $place  The place.
     * @param  string  $verb  The method: takeOutOfService or returnToService.
     */
    private function path(Tool|Area $place, string $verb): string
    {
        return '/api/v1/'.($place instanceof Tool ? 'tools' : 'areas').'/'.$place->public_id.'/'.$verb;
    }

    /**
     * A place as stored now.
     *
     * @param  Tool|Area  $place  The place.
     */
    private function reread(Tool|Area $place): Model
    {
        return $this->stored($place::class)->whereKey($place->id)->sole();
    }

    /**
     * The headers of a key's call.
     *
     * @param  MadeKey  $made  The key.
     * @return array<string, string>
     */
    private function headersOf(MadeKey $made): array
    {
        return ['MH-Integration-Key' => $made->text->text()];
    }
}
