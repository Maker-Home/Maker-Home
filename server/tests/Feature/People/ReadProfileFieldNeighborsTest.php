<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\People\NewProfileField;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readProfileFieldNeighbors (docs/design.md ADM-1, MEM-13): a profile field's place in the list of fields, by
 * key, as listing the fields gives it. The fields on either side are those beside it on the list's own pages,
 * each named by its key and its name, with its place and the list's total. Anyone steps through it, as anyone
 * lists the fields; the fields of the class admins keep for their own work are held back from every caller the
 * list holds them back from, as a neighbor, in the place and in the total, and asked for by key are answered as
 * a key that names no field; and the call is refused for a deleted field, as every operation on a field is, and
 * for a field, since the list takes no filter.
 */
final class ReadProfileFieldNeighborsTest extends PersonProfileTestCase
{
    /** The permissions of an admin who manages the fields. */
    private const array MANAGES = [Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit];

    public function test_the_fields_on_either_side_are_those_beside_it_on_the_lists_own_pages_by_key(): void
    {
        [, $manager] = $this->signedIn(self::MANAGES);
        $stem = 'n'.bin2hex(random_bytes(6));
        $made = [$this->keyed($stem.'c'), $this->keyed($stem.'a'), $this->keyed($stem.'b')];

        $walked = $this->assertStepsAsListed($manager, [$stem.'a', $stem.'b', $stem.'c'], 'a manager');

        $mine = array_values(array_filter($walked, static fn (string $key): bool => str_starts_with($key, $stem)));
        $this->assertSame([$stem.'a', $stem.'b', $stem.'c'], $mine, 'By key, whatever order they were made in.');
        $middle = $this->neighborsOf($stem.'b', $manager)->assertStatus(200);
        $this->assertSame([$stem.'a', $made[1]->name, $stem.'c', $made[0]->name], [$middle->json('previous.id'), $middle->json('previous.name'), $middle->json('next.id'), $middle->json('next.name')], 'A neighbor is named by its key and its name.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $middle->json('previous')), 'A neighbor carries its key, its tag and its name, and nothing else.');
    }

    public function test_the_fields_admins_keep_are_held_back_from_every_caller_the_list_holds_them_back_from(): void
    {
        $stem = 'n'.bin2hex(random_bytes(6));
        $this->keyed($stem.'a');
        $notes = $this->keyed($stem.'b', ProfileFieldVisibility::Admin);
        $this->keyed($stem.'c', ProfileFieldVisibility::Profile);
        [$managerPerson, $manager] = $this->signedIn(self::MANAGES);
        [, $viewer] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$memberPerson, $member] = $this->member();
        $given = [
            'an admin who manages the fields' => $manager,
            'an admin who sees the admins\' class of everyone' => $viewer,
            'a key given the permission to manage the fields' => $this->keyOf($managerPerson, [Permission::MembersProfileFieldEdit]),
        ];
        $heldBack = [
            'nobody' => [],
            'a member' => $member,
            'a personal token of a member' => $this->signedInWithPersonalToken([], $memberPerson)[1],
            'a key given nothing' => $this->keyOf($managerPerson, []),
        ];
        $unknown = $this->neighborsOf('unknown'.bin2hex(random_bytes(6)), [])->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        foreach ($given as $who => $headers) {
            $this->assertStepsAsListed($headers, [$stem.'a', $stem.'b', $stem.'c'], $who);
            $this->assertSame($notes->key, $this->neighborsOf($stem.'a', $headers)->json('next.id'), "{$who}: the admins' field stands next.");
        }
        foreach ($heldBack as $who => $headers) {
            $walked = $this->assertStepsAsListed($headers, [$stem.'a', $stem.'c'], $who);
            $this->assertNotContains($notes->key, $walked, "{$who}: the list holds the admins' field back.");
            $this->assertSame($stem.'c', $this->neighborsOf($stem.'a', $headers)->json('next.id'), "{$who}: the admins' field is never a neighbor.");
            $placed = $this->neighborsOf($notes->key, $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->assertSame($unknown->json('error'), $placed->json('error'), "{$who}: asked for by key, it is answered as a key that names no field.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
        }
    }

    public function test_a_deleted_field_and_an_unknown_key_are_not_found_and_the_read_takes_no_field(): void
    {
        [, $manager] = $this->signedIn(self::MANAGES);
        $field = $this->keyed('n'.bin2hex(random_bytes(6)));
        $deleted = $this->keyed('n'.bin2hex(random_bytes(6)));
        $this->fields->retire($deleted);

        foreach ([$deleted->key, 'unknown'.bin2hex(random_bytes(6)), 'Not-a-key'] as $key) {
            $changed = $this->callOperation('PATCH', '/api/v1/profileFields/'.$key, ['name' => 'Back'], [...$manager, 'If-Match' => '"r0"'])->assertStatus(404);
            $placed = $this->neighborsOf($key, $manager)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->assertSame($changed->json('error'), $placed->json('error'), "{$key}: refused as every operation on a field refuses it.");
        }
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $name => $value) {
            $this->callOperation('GET', '/api/v1/profileFields/'.$field->key."/neighbors?{$name}={$value}", headers: $manager)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$name]]]);
        }
    }

    /**
     * Walk the whole list, a hundred to a page, and hold each of the fields given to its place: the rows on
     * either side, its place, the list's total, and an answer that is not stored to a caller who signed in.
     *
     * @param  array<string, string>  $headers  The caller's headers; none for nobody.
     * @param  list<string>  $keys  The fields' keys.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The keys the walk passed, in order.
     */
    private function assertStepsAsListed(array $headers, array $keys, string $case): array
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/profileFields?limit=100'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $walked[] = (string) ((array) $item)['key'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', '/api/v1/profileFields?limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        $this->assertSame(count($walked), $total, "{$case}: the walk and the total agree.");
        foreach ($keys as $key) {
            $place = array_search($key, $walked, true);
            $this->assertIsInt($place, "{$case}: {$key} is listed.");
            $placed = $this->neighborsOf($key, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$key}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$key}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$key}.");
            if ($headers !== []) {
                $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
            }
        }

        return $walked;
    }

    /**
     * A field of a type that has no choices, under a key the test chose, so its place in the list's order is known.
     *
     * @param  string  $key  Its key.
     * @param  ProfileFieldVisibility  $visibility  Who sees a value of it.
     */
    private function keyed(string $key, ProfileFieldVisibility $visibility = ProfileFieldVisibility::Profile): ProfileField
    {
        $made = $this->fields->create(new NewProfileField($key, 'Field '.bin2hex(random_bytes(4)), $visibility, false, ProfileFieldType::Text, null));
        $this->assertInstanceOf(ProfileField::class, $made);

        return $made;
    }

    /**
     * A key a person made, given some of their permissions.
     *
     * @param  Person  $maker  Who made it.
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyOf(Person $maker, array $permissions): array
    {
        $made = $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), $permissions, CarbonImmutable::now()->addDays(30), null, $maker->publicId());

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * A field's place.
     *
     * @param  string  $key  The field's key.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $key, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/profileFields/'.$key.'/neighbors', headers: $headers);
    }
}
