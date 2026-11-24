<?php

declare(strict_types=1);

namespace Tests\Feature\EventCategories;

use App\Enums\Catalogue\Permission;
use App\Models\EventCategories\EventCategory;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * A rename and a retirement of a category of event take the tag of its row in the list of categories
 * (docs/design.md API-26, EVT-29), the clock stopped: each is refused from a tag another admin's rename moved
 * past, with nothing written and no audit entry, and taken from the current one; a rename answers the row with
 * its new version, and a retired category leaves the list.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class EventCategoryTagsTest extends EventCategoriesTestCase
{
    use GuardedWrites;

    public function test_each_write_of_a_category_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit]);
        $of = function (string $method, ?array $body, bool $answersRecord): \Closure {
            return function () use ($method, $body, $answersRecord): array {
                $category = $this->categories->category();

                return [
                    'method' => $method,
                    'uri' => '/api/v1/eventCategories/'.$category->id,
                    'body' => $body,
                    'meanwhile' => function () use ($category): void {
                        DB::transaction(function () use ($category): void {
                            $stored = $this->stored(EventCategory::class)->where('public_id', $category->id)->firstOrFail();
                            $stored->name = 'Renamed meanwhile '.bin2hex(random_bytes(3));
                            $stored->save();
                        });
                    },
                    'stored' => static fn (): mixed => DB::table('event_categories')->where('public_id', $category->id)->first(),
                    'answersRecord' => $answersRecord,
                ];
            };
        };

        $this->assertStaleRefusedAndCurrentTakenAsSent([
            'changeEventCategory' => $of('PATCH', ['name' => 'Renamed '.bin2hex(random_bytes(3))], true),
            'retireEventCategory' => $of('DELETE', null, false),
        ], $as);
    }
}
