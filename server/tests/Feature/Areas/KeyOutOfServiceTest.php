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
 * actor, and putting it back in service clears both.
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
